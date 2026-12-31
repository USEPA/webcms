# Run with Terraform 1.7+ and the locked providers. All provider calls are mocked.
mock_provider "aws" {
  mock_data "aws_ssm_parameter" {
    defaults = { value = "subnet-0123456789abcdef0,subnet-0123456789abcdef1" }
  }
  mock_data "aws_ecr_repository" {
    defaults = {
      repository_url = "111111111111.dkr.ecr.us-east-1.amazonaws.com/review/clamav"
      arn            = "arn:aws:ecr:us-east-1:111111111111:repository/review/clamav"
    }
  }
  mock_data "aws_iam_policy_document" {
    defaults = { json = "{\"Version\":\"2012-10-17\",\"Statement\":[]}" }
  }
}
mock_provider "random" {}

override_data {
  target = data.aws_ssm_parameter.drupal_security_group
  values = { value = "sg-0123456789abcdef0" }
}

variables {
  sites                       = ["dev", "stage"]
  lb_default_certificate      = "arn:aws:acm:us-east-1:111111111111:certificate/00000000-0000-0000-0000-000000000000"
  db_instance_type            = "db.r6g.large"
  db_instance_count           = 1
  regional_cluster_endpoint   = "database.example.test"
  search_instance_type        = "m5.large.elasticsearch"
  search_instance_count       = 2
  search_instance_storage     = 10
  search_dedicated_node_type  = "m5.large.elasticsearch"
  search_dedicated_node_count = 0
  search_availability_zones   = 2
  cache_instance_type         = "cache.t3.medium"
  cache_instance_count        = 1
  environment                 = "test"
  aws_region                  = "us-east-1"
  tags                        = {}
  iam_prefix                  = "Test"
}

run "default_off" {
  command = plan
  assert {
    condition = (
      length(aws_ecs_service.model_scanner) == 0 &&
      length(aws_security_group.model_scanner) == 0 &&
      length(aws_ssm_parameter.model_scanner) == 0 &&
      length(aws_iam_role.model_scanner_exec) == 0 &&
      length(aws_service_discovery_private_dns_namespace.model_scanner) == 0
    )
    error_message = "The default setup must not allocate any scanner service, domain, endpoint, credentials or security group."
  }
}

run "reject_tag" {
  command = plan
  variables { model_scanner = "approved/clamav:latest" }
  expect_failures = [var.model_scanner]
}

run "reject_public_image" {
  command = plan
  variables { model_scanner = "https://example.org/img@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa" }
  expect_failures = [var.model_scanner]
}

run "reject_bad_digest" {
  command = plan
  variables { model_scanner = "approved/clamav@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa" }
  expect_failures = [var.model_scanner]
}

run "reject_zero" {
  command = plan
  variables { model_scanner_replicas = 0 }
  expect_failures = [var.model_scanner_replicas]
}

run "reject_excess" {
  command = plan
  variables { model_scanner_replicas = 5 }
  expect_failures = [var.model_scanner_replicas]
}

run "one_per_environment" {
  command = plan
  variables { model_scanner = "review/clamav@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa" }
  assert {
    condition = (
      length(aws_ecs_service.model_scanner) == 1 &&
      one(aws_ecs_service.model_scanner).desired_count == 1 &&
      !one(aws_ecs_service.model_scanner).network_configuration[0].assign_public_ip &&
      length(one(aws_ecs_service.model_scanner).load_balancer) == 0
    )
    error_message = "Service must be private and shared."
  }
  assert {
    condition = alltrue([for rule in one(aws_security_group.model_scanner).ingress :
      rule.from_port == 3310 && rule.to_port == 3310 && rule.protocol == "tcp" &&
      one(rule.security_groups) == "sg-0123456789abcdef0" &&
      try(length(rule.cidr_blocks), 0) == 0 && try(length(rule.ipv6_cidr_blocks), 0) == 0
    ]) && length(one(aws_security_group.model_scanner).ingress) == 1
    error_message = "Only the WebCMS security group can reach the scanner port."
  }
  assert {
    condition = (
      length(one(aws_ecs_task_definition.model_scanner).volume) == 0 &&
      one(aws_ecs_task_definition.model_scanner).task_role_arn == null
    )
    error_message = "Scanner must not have access to application storage or credentials."
  }
  assert {
    condition = (
      jsondecode(one(aws_ssm_parameter.model_scanner).value).hostname == "clamav.webcms-test.internal" &&
      jsondecode(one(aws_ssm_parameter.model_scanner).value).port == 3310
    )
    error_message = "Announce the address of the scanner inside the VPC."
  }
}

run "two_replicas" {
  command = plan
  variables {
    model_scanner          = "review/clamav@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
    model_scanner_replicas = 2
  }
  assert {
    condition     = length(aws_ecs_service.model_scanner) == 1 && aws_ecs_service.model_scanner[0].desired_count == 2
    error_message = "Scale the shared service instead of provisioning duplicate infrastructure."
  }
}

run "reject_undersized_scanner" {
  command = plan
  variables { model_scanner_cpu = 512 }
  expect_failures = [var.model_scanner_cpu]
}

run "increase_capacity_without_adding_service" {
  command = plan
  variables {
    model_scanner     = "review/clamav@sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
    model_scanner_cpu = 2048
  }
  assert {
    condition = (
      one(aws_ecs_task_definition.model_scanner).cpu == "2048" &&
      one(aws_ecs_task_definition.model_scanner).memory == "4096" &&
      one(aws_ecs_service.model_scanner).desired_count == 1
    )
    error_message = "A larger CPU allocation must preserve the requested task count."
  }
}
