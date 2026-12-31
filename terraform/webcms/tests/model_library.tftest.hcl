# Run with Terraform 1.7+ and the locked provider. No AWS account or backend.
mock_provider "aws" {
  mock_data "aws_ssm_parameter" {
    defaults = { value = "arn:aws:iam::123456789012:role/fixture" }
  }
}

variables {
  aws_region                          = "us-east-1"
  environment                         = "test"
  site                                = "dev"
  lang                                = "en"
  drupal_hostname                     = "dev.example.test"
  drupal_max_capacity                 = 2
  drupal_state                        = "run"
  image_tag                           = "fixture"
  email_auth_user                     = "fixture"
  email_from                          = "example@example.test"
  email_host                          = "mail.example.test"
  email_port                          = 25
  email_protocol                      = "standard"
  email_enable_workflow_notifications = false
  saml_sp_entity_id                   = "fixture"
  saml_sp_cert                        = "fixture"
  saml_idp_id                         = "fixture"
  saml_idp_sso_url                    = "https://idp.example.test"
  saml_idp_slo_url                    = "https://idp.example.test"
  saml_idp_cert                       = "fixture"
}

override_data {
  target = data.aws_ssm_parameter.model_storage
  values = { value = "{\"file_system_id\":\"fs-87654321\",\"access_point_id\":\"fsap-0123456789abcdef0\"}" }
}
override_data {
  target = data.aws_ssm_parameter.model_scanner
  values = { value = "{\"hostname\":\"scan.example.test\",\"port\":3310}" }
}

run "default_off" {
  command = plan
  assert {
    condition = alltrue([for task in [aws_ecs_task_definition.drupal_task, aws_ecs_task_definition.drush_task] :
      length(task.volume) == 0 && alltrue([for container in jsondecode(task.container_definitions) :
        !can(container.mountPoints) && !anytrue([for e in container.environment : startswith(e.name, "WEBCMS_MODEL_")])
      ])
    ])
    error_message = "An unconfigured site must keep the original task definitions."
  }
}

run "reject_invalid_reference" {
  command = plan
  variables {
    model_libraries = {
      dev-en = {
        storage = { file_system_id = "fs-12345678", access_point_id = "fs-12345678" }
        scanner = null
      }
    }
  }
  expect_failures = [var.model_libraries]
}

run "reject_url_or_bad_port" {
  command = plan
  variables {
    model_libraries = {
      dev-en = {
        storage = null
        scanner = { hostname = "https://example.test", port = 65536 }
      }
    }
  }
  expect_failures = [var.model_libraries]
}

run "existing_services" {
  command = plan
  variables {
    model_libraries = {
      dev-en = {
        storage = { file_system_id = "fs-12345678", access_point_id = "fsap-0123456789abcdef0" }
        scanner = { hostname = "scanner.example.test", port = 3311 }
      }
    }
  }
  assert {
    condition = alltrue([for task in [aws_ecs_task_definition.drupal_task, aws_ecs_task_definition.drush_task] :
      length(task.volume) == 1 && alltrue([for efs in one(task.volume).efs_volume_configuration :
        efs.file_system_id == "fs-12345678" && efs.transit_encryption == "ENABLED" &&
        one(efs.authorization_config).iam == "ENABLED" && one(efs.authorization_config).access_point_id == "fsap-0123456789abcdef0"
        ]) && alltrue([for container in jsondecode(task.container_definitions) :
        container.name == "nginx" ? !can(container.mountPoints) && !anytrue([for e in container.environment : startswith(e.name, "WEBCMS_MODEL_")]) :
        (one(container.mountPoints).containerPath == "/mnt/webcms-models" && one(container.mountPoints).sourceVolume == one(task.volume).name &&
          { for e in container.environment : e.name => e.value if startswith(e.name, "WEBCMS_MODEL_") } == {
            WEBCMS_MODEL_LIBRARY      = "1"
            WEBCMS_MODEL_LIBRARY_PATH = "/mnt/webcms-models"
            WEBCMS_MODEL_CLAMAV_HOST  = "scanner.example.test"
            WEBCMS_MODEL_CLAMAV_PORT  = "3311"
        })
      ])
    ])
    error_message = "Web and Drush must share a protected mount and scanner settings. Nginx must have neither."
  }
  assert {
    condition     = length(data.aws_ssm_parameter.model_storage) + length(data.aws_ssm_parameter.model_scanner) == 0
    error_message = "Reusing approved services must not require new infrastructure parameters."
  }
}

run "other_language" {
  command = plan
  variables {
    lang            = "es"
    model_libraries = { dev-en = { storage = null, scanner = null } }
  }
  assert {
    condition     = length(aws_ecs_task_definition.drupal_task.volume) == 0 && length(aws_ecs_task_definition.drush_task.volume) == 0
    error_message = "Approval for one language must not enable another."
  }
}

run "managed_services" {
  command = plan
  variables {
    model_libraries = { dev-en = { storage = null, scanner = null } }
  }
  assert {
    condition = alltrue([for task in [aws_ecs_task_definition.drupal_task, aws_ecs_task_definition.drush_task] :
      one(one(task.volume).efs_volume_configuration).file_system_id == "fs-87654321" &&
      contains([for item in jsondecode(task.container_definitions)[0].environment : item.value if item.name == "WEBCMS_MODEL_CLAMAV_HOST"], "scan.example.test")
    ])
    error_message = "Both task definitions must resolve the managed service bindings."
  }
}

run "reuse_scanner_only" {
  command = plan
  variables {
    model_libraries = {
      dev-en = {
        storage = null
        scanner = { hostname = "existing.example.test", port = 3311 }
      }
    }
  }
  assert {
    condition = (
      length(data.aws_ssm_parameter.model_scanner) == 0 &&
      one(data.aws_ssm_parameter.model_storage).name == "/webcms/test/dev/en/model-library/storage" &&
      one(one(aws_ecs_task_definition.drupal_task.volume).efs_volume_configuration).file_system_id == "fs-87654321" &&
      contains([for e in jsondecode(aws_ecs_task_definition.drush_task.container_definitions)[0].environment : e.value], "existing.example.test")
    )
    error_message = "An existing scanner must work with newly provisioned storage."
  }
}

run "reuse_storage_only" {
  command = plan
  variables {
    model_libraries = {
      dev-en = {
        storage = { file_system_id = "fs-12345678", access_point_id = "fsap-0123456789abcdef0" }
        scanner = null
      }
    }
  }
  assert {
    condition = (
      length(data.aws_ssm_parameter.model_storage) == 0 &&
      one(data.aws_ssm_parameter.model_scanner).name == "/webcms/test/model-library/scanner" &&
      one(one(aws_ecs_task_definition.drush_task.volume).efs_volume_configuration).file_system_id == "fs-12345678" &&
      contains([for e in jsondecode(aws_ecs_task_definition.drupal_task.container_definitions)[0].environment : e.value], "scan.example.test")
    )
    error_message = "An existing storage access point must work with the shared scanner."
  }
}

run "reject_shared_directory" {
  command = plan
  variables {
    model_libraries = {
      for key in ["dev-en", "stage-es"] : key => {
        storage = { file_system_id = "fs-12345678", access_point_id = "fsap-0123456789abcdef0" }
        scanner = null
      }
    }
  }
  expect_failures = [var.model_libraries]
}
