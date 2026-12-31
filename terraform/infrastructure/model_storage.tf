# Keep persistent storage independent of the application switch. Disabling
# scene imports must leave existing files and backups in place.
variable "model_storage_sites" {
  description = "Site and language keys that need a new model file system, such as dev-en. Omit sites that reuse existing storage."
  type        = set(string)
  default     = []
}

locals {
  # Indexing local.sites makes a misspelled site or language fail at plan time.
  model_storage_sites   = { for key in var.model_storage_sites : key => local.sites[key] }
  model_storage_enabled = length(var.model_storage_sites) > 0
}

resource "aws_efs_file_system" "model_storage" {
  for_each = local.model_storage_sites

  encrypted = true
  tags      = merge(var.tags, { Name = "webcms-${var.environment}-${each.key}-models" })

  lifecycle {
    prevent_destroy = true
  }
}

resource "aws_efs_backup_policy" "model_storage" {
  for_each = local.model_storage_sites

  file_system_id = aws_efs_file_system.model_storage[each.key].id
  backup_policy {
    status = "ENABLED"
  }
}

resource "aws_efs_access_point" "model_storage" {
  for_each = local.model_storage_sites

  file_system_id = aws_efs_file_system.model_storage[each.key].id
  tags           = var.tags

  # Drupal and Drush both run PHP as www-data in the Alpine images.
  posix_user {
    uid = 82
    gid = 82
  }

  root_directory {
    path = "/models"
    creation_info {
      owner_uid   = 82
      owner_gid   = 82
      permissions = "0700"
    }
  }
}

# Grant mount and write to the site's task role through its access point.
# Explicit denies also constrain clients with separate IAM grants.
resource "aws_efs_file_system_policy" "model_storage" {
  for_each = local.model_storage_sites

  file_system_id = aws_efs_file_system.model_storage[each.key].id
  policy = jsonencode({
    Version = "2012-10-17"
    Statement = [
      {
        Effect    = "Allow"
        Principal = { AWS = aws_iam_role.drupal_task[each.key].arn }
        Action    = ["elasticfilesystem:ClientMount", "elasticfilesystem:ClientWrite"]
        Resource  = aws_efs_file_system.model_storage[each.key].arn
        Condition = {
          Bool         = { "aws:SecureTransport" = "true" }
          StringEquals = { "elasticfilesystem:AccessPointArn" = aws_efs_access_point.model_storage[each.key].arn }
        }
      },
      {
        # The Drupal security group is shared. Deny sibling task roles even
        # if an extra IAM policy grants them client access to every file system.
        Effect = "Deny"
        Principal = {
          AWS = [for key, role in aws_iam_role.drupal_task : role.arn if key != each.key]
        }
        Action   = "elasticfilesystem:Client*"
        Resource = aws_efs_file_system.model_storage[each.key].arn
      },
      {
        Effect    = "Deny"
        Principal = "*"
        Action    = "elasticfilesystem:ClientRootAccess"
        Resource  = aws_efs_file_system.model_storage[each.key].arn
      },
      {
        Effect    = "Deny"
        Principal = "*"
        Action    = "elasticfilesystem:Client*"
        Resource  = aws_efs_file_system.model_storage[each.key].arn
        Condition = { Bool = { "aws:SecureTransport" = "false" } }
      },
      {
        Effect    = "Deny"
        Principal = "*"
        Action    = "elasticfilesystem:Client*"
        Resource  = aws_efs_file_system.model_storage[each.key].arn
        Condition = {
          StringNotEquals = { "elasticfilesystem:AccessPointArn" = aws_efs_access_point.model_storage[each.key].arn }
        }
      }
    ]
  })
}

# All WebCMS tasks use the environment's Drupal security group. One pair
# of NFS rules covers the managed storage across its sites and languages.
resource "aws_security_group" "model_storage" {
  count = local.model_storage_enabled ? 1 : 0

  name        = "webcms-${var.environment}-model-storage"
  description = "Private NFS access for WebCMS model files"
  vpc_id      = data.aws_ssm_parameter.vpc_id.value
  tags        = var.tags

  ingress {
    protocol        = "tcp"
    from_port       = 2049
    to_port         = 2049
    security_groups = [data.aws_ssm_parameter.drupal_security_group.value]
  }
}

resource "aws_security_group_rule" "model_storage_egress" {
  count = local.model_storage_enabled ? 1 : 0

  type                     = "egress"
  protocol                 = "tcp"
  from_port                = 2049
  to_port                  = 2049
  security_group_id        = data.aws_ssm_parameter.drupal_security_group.value
  source_security_group_id = aws_security_group.model_storage[0].id
}

data "aws_subnet" "model_storage" {
  count = local.model_storage_enabled ? length(local.private_subnets) : 0

  id     = local.private_subnets[count.index]
  vpc_id = data.aws_ssm_parameter.vpc_id.value
}

locals {
  # EFS allows one mount target per zone. Use a stable subnet when several
  # private subnets serve the same zone, even if the SSM list is reordered.
  model_subnets_by_zone = {
    for subnet in data.aws_subnet.model_storage : subnet.availability_zone_id => subnet.id...
  }
  model_mount_targets = {
    for pair in setproduct(var.model_storage_sites, keys(local.model_subnets_by_zone)) :
    "${pair[0]}-${pair[1]}" => {
      site   = pair[0]
      subnet = sort(local.model_subnets_by_zone[pair[1]])[0]
    }
  }
}

resource "aws_efs_mount_target" "model_storage" {
  for_each = local.model_mount_targets

  # Attach the restrictive policy before the default anonymous mount can be reached.
  depends_on = [aws_efs_file_system_policy.model_storage]

  file_system_id  = aws_efs_file_system.model_storage[each.value.site].id
  subnet_id       = each.value.subnet
  security_groups = [aws_security_group.model_storage[0].id]
}

resource "aws_ssm_parameter" "model_storage" {
  for_each = local.model_storage_sites

  depends_on = [
    aws_efs_mount_target.model_storage,
    aws_efs_backup_policy.model_storage,
    aws_security_group_rule.model_storage_egress
  ]

  name = "/webcms/${var.environment}/${each.value.site}/${each.value.lang}/model-library/storage"
  type = "String"
  value = jsonencode({
    file_system_id  = aws_efs_file_system.model_storage[each.key].id
    access_point_id = aws_efs_access_point.model_storage[each.key].id
  })
  tags = var.tags
}
