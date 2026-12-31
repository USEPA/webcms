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

run "reject_incomplete_key" {
  command = plan
  variables {
    model_libraries = { dev = { scanner = null } }
  }
  expect_failures = [var.model_libraries]
}

run "reject_url" {
  command = plan
  variables {
    model_libraries = { dev-en = { scanner = { hostname = "https://example.test", port = 3310 } } }
  }
  expect_failures = [var.model_libraries]
}

run "reject_bad_port" {
  command = plan
  variables {
    model_libraries = { dev-en = { scanner = { hostname = "scanner.example.test", port = 65536 } } }
  }
  expect_failures = [var.model_libraries]
}

run "existing_scanner" {
  command = plan
  override_data {
    target = data.aws_ssm_parameter.drupal_s3_bucket
    values = { value = "webcms-dev-en-uploads-fixture" }
  }
  variables {
    model_libraries = { dev-en = { scanner = { hostname = "scanner.example.test", port = 3311 } } }
  }
  assert {
    condition = alltrue([for task in [aws_ecs_task_definition.drupal_task, aws_ecs_task_definition.drush_task] :
      length(task.volume) == 0 && task.task_role_arn == data.aws_ssm_parameter.drupal_iam_task.value &&
      alltrue([for container in jsondecode(task.container_definitions) :
        !can(container.mountPoints) && (container.name == "nginx" ?
          !anytrue([for e in container.environment : startswith(e.name, "WEBCMS_MODEL_") || e.name == "WEBCMS_S3_BUCKET"]) :
          { for e in container.environment : e.name => e.value if startswith(e.name, "WEBCMS_MODEL_") || contains(["WEBCMS_S3_BUCKET", "WEBCMS_S3_REGION"], e.name) } == {
            WEBCMS_S3_BUCKET         = "webcms-dev-en-uploads-fixture"
            WEBCMS_S3_REGION         = "us-east-1"
            WEBCMS_MODEL_LIBRARY     = "1"
            WEBCMS_MODEL_CLAMAV_HOST = "scanner.example.test"
            WEBCMS_MODEL_CLAMAV_PORT = "3311"
          }
        )
      ])
    ])
    error_message = "Drupal and Drush must share the site's existing bucket, region, role and scanner settings without changing nginx or mounting a volume."
  }
  assert {
    condition     = length(data.aws_ssm_parameter.model_scanner) == 0
    error_message = "An existing scanner must work without new infrastructure parameters."
  }
}

run "other_language" {
  command = plan
  variables {
    lang            = "es"
    model_libraries = { dev-en = { scanner = null } }
  }
  assert {
    condition = length(data.aws_ssm_parameter.model_scanner) == 0 && alltrue([for task in [aws_ecs_task_definition.drupal_task, aws_ecs_task_definition.drush_task] :
      alltrue([for container in jsondecode(task.container_definitions) :
        !anytrue([for e in container.environment : startswith(e.name, "WEBCMS_MODEL_")])
      ])
    ])
    error_message = "Approval for one language must not enable another."
  }
}

run "managed_scanner" {
  command = plan
  override_data {
    target = data.aws_ssm_parameter.drupal_s3_bucket
    values = { value = "webcms-stage-es-uploads-fixture" }
  }
  variables {
    site            = "stage"
    lang            = "es"
    model_libraries = { stage-es = { scanner = null } }
  }
  assert {
    condition = (
      one(data.aws_ssm_parameter.model_scanner).name == "/webcms/test/model-library/scanner" &&
      data.aws_ssm_parameter.drupal_s3_bucket.name == "/webcms/test/stage/es/drupal/s3-bucket" &&
      alltrue([for task in [aws_ecs_task_definition.drupal_task, aws_ecs_task_definition.drush_task] :
        length(task.volume) == 0 &&
        { for e in jsondecode(task.container_definitions)[0].environment : e.name => e.value if startswith(e.name, "WEBCMS_MODEL_") || e.name == "WEBCMS_S3_BUCKET" } == {
          WEBCMS_S3_BUCKET         = "webcms-stage-es-uploads-fixture"
          WEBCMS_MODEL_LIBRARY     = "1"
          WEBCMS_MODEL_CLAMAV_HOST = "scan.example.test"
          WEBCMS_MODEL_CLAMAV_PORT = "3310"
        }
      ])
    )
    error_message = "The shared scanner uses the environment binding while storage stays specific to the site and language."
  }
}
