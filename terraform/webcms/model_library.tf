# Only a listed site and language can activate the library. A null binding
# selects the matching resource from the separate infrastructure state.
variable "model_libraries" {
  description = "Map of site-language keys to ClamAV bindings. Use scanner = null for the shared scanner provisioned by the infrastructure module."
  type = map(object({
    scanner = object({ hostname = string, port = number })
  }))
  default = {}

  validation {
    condition = alltrue([for key, library in var.model_libraries :
      can(regex("^[a-zA-Z0-9-]+-(en|es)$", key)) && library != null
    ])
    error_message = "Specify a site and language such as dev-en with a scanner selection."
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
}

data "aws_ssm_parameter" "model_scanner" {
  count = local.model_enabled && try(local.model_library.scanner, null) == null ? 1 : 0
  name  = "/webcms/${var.environment}/model-library/scanner"
}

locals {
  model_scanner = length(data.aws_ssm_parameter.model_scanner) > 0 ? jsondecode(data.aws_ssm_parameter.model_scanner[0].value) : try(local.model_library.scanner, null)

  # Both tasks already receive the site uploads bucket and region.
  application_environment = concat(local.drupal_environment, local.model_enabled ? [
    { name = "WEBCMS_MODEL_LIBRARY", value = "1" },
    { name = "WEBCMS_MODEL_CLAMAV_HOST", value = local.model_scanner.hostname },
    { name = "WEBCMS_MODEL_CLAMAV_PORT", value = tostring(local.model_scanner.port) },
  ] : [])
}
