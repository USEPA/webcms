# Provision one private scanner per environment only when an approved service
# is unavailable. The application selects its endpoint separately.
variable "model_scanner" {
  description = "Local private ECR repository path and reviewed image digest, e.g. approved/clamav@sha256:<64 lowercase hex digits>. Leave null to reuse an existing scanner."
  type        = string
  default     = null

  validation {
    condition = var.model_scanner == null ? true : can(regex(
      "^[a-z0-9]+([._/-][a-z0-9]+)*@sha256:[0-9a-f]{64}$", var.model_scanner
    ))
    error_message = "Specify a private ECR repository path and SHA-256 digest without a hostname or tag."
  }
}

variable "model_scanner_cpu" {
  description = "CPU units per scanner task. Use 2048 if concurrent scans approach the time limit."
  type        = number
  default     = 1024

  validation {
    condition     = contains([1024, 2048], var.model_scanner_cpu)
    error_message = "Choose 1024 or 2048 CPU units for the 4 GiB scanner task."
  }
}

variable "model_scanner_replicas" {
  description = "Number of shared scanner tasks when provisioned. A second task adds redundancy and doubles the compute cost."
  type        = number
  default     = 1

  validation {
    condition     = contains([1, 2], var.model_scanner_replicas)
    error_message = "Choose one or two scanner tasks."
  }
}

locals {
  model_scanner_count = var.model_scanner == null ? 0 : 1
  model_scanner_name  = "webcms-${var.environment}-model-scanner"
  model_scanner_port  = 3310
}

data "aws_ecr_repository" "model_scanner" {
  count = local.model_scanner_count
  name  = split("@", var.model_scanner)[0]
}

# The scanner accepts connections from the WebCMS tasks in this environment.
# HTTPS supports private image pulls, log delivery and signature updates.
resource "aws_security_group" "model_scanner" {
  count  = local.model_scanner_count
  name   = local.model_scanner_name
  vpc_id = data.aws_ssm_parameter.vpc_id.value
  tags   = var.tags

  ingress {
    protocol        = "tcp"
    from_port       = local.model_scanner_port
    to_port         = local.model_scanner_port
    security_groups = [data.aws_ssm_parameter.drupal_security_group.value]
  }

  egress {
    protocol    = "tcp"
    from_port   = 443
    to_port     = 443
    cidr_blocks = ["0.0.0.0/0"]
  }
}

resource "aws_security_group_rule" "drupal_model_scanner" {
  count                    = local.model_scanner_count
  type                     = "egress"
  security_group_id        = data.aws_ssm_parameter.drupal_security_group.value
  source_security_group_id = aws_security_group.model_scanner[0].id
  protocol                 = "tcp"
  from_port                = local.model_scanner_port
  to_port                  = local.model_scanner_port
}

resource "aws_service_discovery_private_dns_namespace" "model_scanner" {
  count = local.model_scanner_count
  name  = "webcms-${var.environment}.internal"
  vpc   = data.aws_ssm_parameter.vpc_id.value
  tags  = var.tags
}

resource "aws_service_discovery_service" "model_scanner" {
  count = local.model_scanner_count
  name  = "clamav"
  tags  = var.tags

  dns_config {
    namespace_id   = aws_service_discovery_private_dns_namespace.model_scanner[0].id
    routing_policy = "MULTIVALUE"

    dns_records {
      ttl  = 10
      type = "A"
    }
  }

  health_check_custom_config {
    failure_threshold = 1
  }
}

resource "aws_cloudwatch_log_group" "model_scanner" {
  count             = local.model_scanner_count
  name              = "/webcms/${var.environment}/model-library/scanner"
  retention_in_days = 30
  tags              = var.tags
}

# Only the Fargate execution agent needs credentials. The scanner has no
# application task role, Secrets Manager bindings or shared file mounts.
resource "aws_iam_role" "model_scanner_exec" {
  count              = local.model_scanner_count
  name               = "${var.iam_prefix}-${var.aws_region}-${var.environment}-ScannerExecution"
  assume_role_policy = data.aws_iam_policy_document.ecs_task_assume.json
  tags               = var.tags
}

resource "aws_iam_role_policy" "model_scanner_exec" {
  count = local.model_scanner_count
  name  = "ScannerImageAndLogs"
  role  = aws_iam_role.model_scanner_exec[0].name

  policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Effect   = "Allow"
        Action   = ["ecr:GetAuthorizationToken"]
        Resource = "*"
      },
      {
        Effect   = "Allow"
        Action   = ["ecr:BatchCheckLayerAvailability", "ecr:GetDownloadUrlForLayer", "ecr:BatchGetImage"]
        Resource = data.aws_ecr_repository.model_scanner[0].arn
      },
      {
        Effect   = "Allow"
        Action   = ["logs:CreateLogStream", "logs:PutLogEvents"]
        Resource = "${aws_cloudwatch_log_group.model_scanner[0].arn}:log-stream:*"
      }
    ]
  })
}

resource "aws_ecs_task_definition" "model_scanner" {
  count                    = local.model_scanner_count
  family                   = local.model_scanner_name
  execution_role_arn       = aws_iam_role.model_scanner_exec[0].arn
  requires_compatibilities = ["FARGATE"]
  network_mode             = "awsvpc"
  cpu                      = var.model_scanner_cpu
  memory                   = 4096
  tags                     = var.tags

  runtime_platform {
    operating_system_family = "LINUX"
    cpu_architecture        = "X86_64"
  }

  container_definitions = jsonencode([{
    name         = "clamav"
    image        = "${data.aws_ecr_repository.model_scanner[0].repository_url}@${split("@", var.model_scanner)[1]}"
    essential    = true
    environment  = [{ name = "TZ", value = "UTC" }]
    portMappings = [{ containerPort = local.model_scanner_port, protocol = "tcp" }]

    healthCheck = {
      command     = ["CMD", "clamdscan", "--ping=1"]
      interval    = 30
      timeout     = 5
      retries     = 3
      startPeriod = 180
    }

    logConfiguration = {
      logDriver = "awslogs"
      options = {
        awslogs-group         = aws_cloudwatch_log_group.model_scanner[0].name
        awslogs-region        = var.aws_region
        awslogs-stream-prefix = "clamav"
      }
    }
  }])
}

resource "aws_ecs_service" "model_scanner" {
  count                 = local.model_scanner_count
  name                  = local.model_scanner_name
  cluster               = aws_ecs_cluster.cluster.arn
  task_definition       = aws_ecs_task_definition.model_scanner[0].arn
  desired_count         = var.model_scanner_replicas
  launch_type           = "FARGATE"
  platform_version      = "1.4.0"
  wait_for_steady_state = true
  tags                  = var.tags

  deployment_circuit_breaker {
    enable   = true
    rollback = true
  }

  network_configuration {
    subnets          = local.private_subnets
    security_groups  = [aws_security_group.model_scanner[0].id]
    assign_public_ip = false
  }

  service_registries {
    registry_arn = aws_service_discovery_service.model_scanner[0].arn
  }

  depends_on = [aws_iam_role_policy.model_scanner_exec]
}

resource "aws_ssm_parameter" "model_scanner" {
  count = local.model_scanner_count
  name  = "/webcms/${var.environment}/model-library/scanner"
  type  = "String"
  value = jsonencode({
    hostname = "${aws_service_discovery_service.model_scanner[0].name}.${aws_service_discovery_private_dns_namespace.model_scanner[0].name}"
    port     = local.model_scanner_port
  })
  tags = var.tags

  depends_on = [aws_ecs_service.model_scanner, aws_security_group_rule.drupal_model_scanner]
}
