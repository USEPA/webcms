# A null scanner selects the environment service from the shared infrastructure state.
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

variable "model_library_approvals" {
  description = "Independently reviewed scene archives by site and language. Omit these sites from model_libraries. Use nonsecret review references."
  type = map(list(object({
    sha256     = string
    scanned_at = number
    expires_at = number
    reviewer   = string
    evidence   = string
    verdict    = string
  })))
  default = {}

  validation {
    condition = alltrue([for key, records in var.model_library_approvals : try(
      can(regex("^[a-zA-Z0-9-]+-(en|es)$", key)) && length(records) >= 1 && length(records) <= 16 &&
      length(distinct([for record in records : record.sha256])) == length(records) &&
      alltrue([for record in records :
        can(regex("^[0-9a-f]{64}$", record.sha256)) && record.verdict == "clean" &&
        alltrue([for text in [record.reviewer, record.evidence] :
          can(regex("^[ -~]{1,120}$", text)) && trimspace(text) == text
        ]) &&
        floor(record.scanned_at) == record.scanned_at && floor(record.expires_at) == record.expires_at &&
        record.scanned_at > 0 && record.expires_at > record.scanned_at &&
        record.expires_at - record.scanned_at <= 90 * 86400
      ]),
      false
    )])
    error_message = "Supply 1 to 16 unique clean reviews per site and language with lowercase SHA-256, reviewer, evidence and UTC seconds valid for up to 90 days."
  }
}

locals {
  # A duplicate site key is a plan error. Never choose between two policies.
  model_modes = {
    for key in concat(keys(var.model_libraries), keys(var.model_library_approvals)) :
    key => contains(keys(var.model_library_approvals), key) ? "approved" : "scanner"
  }
  model_site = "${var.site}-${var.lang}"
  model_mode = lookup(local.model_modes, local.model_site, null)
}

data "aws_ssm_parameter" "model_scanner" {
  count = local.model_mode == "scanner" && try(var.model_libraries[local.model_site].scanner, null) == null ? 1 : 0
  name  = "/webcms/${var.environment}/model-library/scanner"
}

locals {
  model_scanner = length(data.aws_ssm_parameter.model_scanner) > 0 ? jsondecode(data.aws_ssm_parameter.model_scanner[0].value) : try(var.model_libraries[local.model_site].scanner, null)

  # Both tasks already receive the site uploads bucket and region.
  application_environment = concat(
    local.drupal_environment,
    local.model_mode == null ? [] : [{ name = "WEBCMS_MODEL_LIBRARY", value = "1" }],
    local.model_mode == "approved" ? [
      { name = "WEBCMS_MODEL_APPROVALS", value = jsonencode(var.model_library_approvals[local.model_site]) }
    ] : [],
    local.model_mode == "scanner" ? [
      { name = "WEBCMS_MODEL_CLAMAV_HOST", value = local.model_scanner.hostname },
      { name = "WEBCMS_MODEL_CLAMAV_PORT", value = tostring(local.model_scanner.port) },
    ] : []
  )
}
