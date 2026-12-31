# Only a listed site and language can activate the library. A null binding
# selects the matching resource from the separate infrastructure state.
variable "model_libraries" {
  description = "Map of site-language keys to EFS and ClamAV bindings. Use null for a binding provisioned by the infrastructure module."
  type = map(object({
    storage = object({ file_system_id = string, access_point_id = string })
    scanner = object({ hostname = string, port = number })
  }))
  default = {}

  validation {
    condition = alltrue([for key, library in var.model_libraries :
      can(regex("^[a-zA-Z0-9-]+-(en|es)$", key)) && library != null
    ])
    error_message = "Specify a site and language such as dev-en with both a storage and a scanner selection."
  }

  validation {
    condition = alltrue([for library in var.model_libraries :
      try(library.storage, null) == null ? true : (
        can(regex("^fs-([a-f0-9]{8}|[a-f0-9]{17})$", library.storage.file_system_id)) &&
        can(regex("^fsap-[a-f0-9]{17}$", library.storage.access_point_id))
      )
    ])
    error_message = "Existing storage needs an EFS file system ID and a dedicated access point ID."
  }

  validation {
    condition = length(distinct([
      for library in var.model_libraries : library.storage.access_point_id if try(library.storage, null) != null
    ])) == length([for library in var.model_libraries : library if try(library.storage, null) != null])
    error_message = "Give each site and language its own EFS access point."
  }

  validation {
    condition = alltrue([for library in var.model_libraries :
      try(library.scanner, null) == null ? true : try(
        length(library.scanner.hostname) <= 253 &&
        can(regex("^([A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?[.])+[A-Za-z][A-Za-z0-9-]{0,61}[A-Za-z0-9]$", library.scanner.hostname)) &&
        library.scanner.port >= 1 && library.scanner.port <= 65535 && floor(library.scanner.port) == library.scanner.port,
        false
      )
    ])
    error_message = "Use a private ClamAV DNS name without a URL scheme and an integer TCP port from 1 to 65535."
  }
}

locals {
  model_library = lookup(var.model_libraries, "${var.site}-${var.lang}", null)
  model_enabled = local.model_library != null
  model_path    = "/mnt/webcms-models"
}

data "aws_ssm_parameter" "model_storage" {
  count = local.model_enabled && try(local.model_library.storage, null) == null ? 1 : 0
  name  = "/webcms/${var.environment}/${var.site}/${var.lang}/model-library/storage"
}

data "aws_ssm_parameter" "model_scanner" {
  count = local.model_enabled && try(local.model_library.scanner, null) == null ? 1 : 0
  name  = "/webcms/${var.environment}/model-library/scanner"
}

locals {
  model_storage = length(data.aws_ssm_parameter.model_storage) > 0 ? jsondecode(data.aws_ssm_parameter.model_storage[0].value) : try(local.model_library.storage, null)
  model_scanner = length(data.aws_ssm_parameter.model_scanner) > 0 ? jsondecode(data.aws_ssm_parameter.model_scanner[0].value) : try(local.model_library.scanner, null)

  model_mount = local.model_enabled ? {
    mountPoints = [{ sourceVolume = "model-library", containerPath = local.model_path, readOnly = false }]
  } : {}

  application_environment = concat(local.drupal_environment, local.model_enabled ? [
    { name = "WEBCMS_MODEL_LIBRARY", value = "1" },
    { name = "WEBCMS_MODEL_LIBRARY_PATH", value = local.model_path },
    { name = "WEBCMS_MODEL_CLAMAV_HOST", value = local.model_scanner.hostname },
    { name = "WEBCMS_MODEL_CLAMAV_PORT", value = tostring(local.model_scanner.port) },
  ] : [])
}
