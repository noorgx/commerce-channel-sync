variable "region" {
  type    = string
  default = "eu-west-2"
}

variable "image" {
  description = "Container image for app, Horizon and scheduler (one image, three commands)"
  type        = string
}

variable "domain_certificate_arn" {
  description = "ACM certificate for the public hostname (webhooks and admin)"
  type        = string
}

variable "app_count" {
  type    = number
  default = 2
}

variable "worker_count" {
  type    = number
  default = 2
}
