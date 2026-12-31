# Exercise opt-in storage with three private subnets spread across two zones.
mock_provider "aws" {
  mock_data "aws_ssm_parameter" {
    defaults = { value = "subnet-0123456789abcdef0,subnet-0123456789abcdef1" }
  }
  mock_data "aws_iam_policy_document" {
    defaults = { json = "{\"Version\":\"2012-10-17\",\"Statement\":[]}" }
  }
}
mock_provider "random" {}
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

override_data {
  target = data.aws_ssm_parameter.private_subnets
  values = { value = "subnet-00000001,subnet-00000002,subnet-00000003" }
}
override_data {
  target = data.aws_subnet.model_storage[0]
  values = { id = "subnet-00000001", availability_zone_id = "test-a" }
}
override_data {
  target = data.aws_subnet.model_storage[1]
  values = { id = "subnet-00000002", availability_zone_id = "test-b" }
}
override_data {
  target = data.aws_subnet.model_storage[2]
  values = { id = "subnet-00000003", availability_zone_id = "test-a" }
}

run "disabled" {
  command = plan
  assert {
    condition = (
      length(aws_efs_file_system.model_storage) == 0 &&
      length(aws_efs_mount_target.model_storage) == 0 &&
      length(aws_ssm_parameter.model_storage) == 0 &&
      length(aws_security_group.model_storage) == 0 &&
      length(aws_security_group_rule.model_storage_egress) == 0 &&
      length(data.aws_subnet.model_storage) == 0
    )
    error_message = "An unconfigured environment must keep its existing storage and networking."
  }
}

run "opt_in" {
  command = plan
  variables {
    model_storage_sites = ["dev-en", "stage-es"]
  }
  assert {
    condition = (
      toset(keys(aws_efs_file_system.model_storage)) == var.model_storage_sites &&
      length(aws_efs_mount_target.model_storage) == 4 &&
      length(aws_ssm_parameter.model_storage) == 2 &&
      length(aws_security_group.model_storage) == 1 &&
      aws_security_group_rule.model_storage_egress[0].from_port == 2049 &&
      aws_security_group_rule.model_storage_egress[0].to_port == 2049
    )
    error_message = "Each selected site needs one mount target per zone and the shared NFS rules."
  }
  assert {
    condition = (
      aws_efs_file_system.model_storage["dev-en"].encrypted &&
      aws_efs_backup_policy.model_storage["dev-en"].backup_policy[0].status == "ENABLED" &&
      aws_efs_access_point.model_storage["dev-en"].root_directory[0].creation_info[0].permissions == "0700" &&
      aws_ssm_parameter.model_storage["dev-en"].name == "/webcms/test/dev/en/model-library/storage"
    )
    error_message = "The library needs private encrypted storage, backups and a site-specific parameter."
  }
}
