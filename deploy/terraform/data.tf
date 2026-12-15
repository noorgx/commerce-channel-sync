resource "aws_db_subnet_group" "main" {
  name       = "channel-sync"
  subnet_ids = module.vpc.private_subnets
}

resource "aws_db_instance" "mysql" {
  identifier                  = "channel-sync"
  engine                      = "mysql"
  engine_version              = "8.4"
  instance_class              = "db.t4g.medium"
  allocated_storage           = 50
  storage_encrypted           = true
  db_name                     = "sync"
  username                    = "sync"
  manage_master_user_password = true # password lives in Secrets Manager, never in state as plain text
  multi_az                    = true
  db_subnet_group_name        = aws_db_subnet_group.main.name
  vpc_security_group_ids      = [aws_security_group.data.id]
  backup_retention_period     = 14
  deletion_protection         = true
  skip_final_snapshot         = false
  final_snapshot_identifier   = "channel-sync-final"
}

resource "aws_elasticache_subnet_group" "main" {
  name       = "channel-sync"
  subnet_ids = module.vpc.private_subnets
}

# Queues, rate-limit buckets, locks and metrics counters.
resource "aws_elasticache_replication_group" "valkey" {
  replication_group_id       = "channel-sync"
  description                = "Queues, rate limits, locks"
  engine                     = "valkey"
  engine_version             = "8.0"
  node_type                  = "cache.t4g.small"
  num_cache_clusters         = 2
  automatic_failover_enabled = true
  transit_encryption_enabled = true
  at_rest_encryption_enabled = true
  subnet_group_name          = aws_elasticache_subnet_group.main.name
  security_group_ids         = [aws_security_group.data.id]
}

# Amazon SP-API delivers ORDER_CHANGE notifications to SQS (no HTTP webhooks). Polling searchOrders every 3 minutes
# is the baseline; this queue is the faster path when the seller account is connected.
resource "aws_sqs_queue" "amazon_notifications" {
  name                       = "channel-sync-amazon-notifications"
  message_retention_seconds  = 345600
  visibility_timeout_seconds = 60
  redrive_policy             = jsonencode({ deadLetterTargetArn = aws_sqs_queue.amazon_dlq.arn, maxReceiveCount = 5 })
}

resource "aws_sqs_queue" "amazon_dlq" {
  name = "channel-sync-amazon-notifications-dlq"
}

resource "aws_secretsmanager_secret" "channels" {
  name        = "channel-sync/channels"
  description = "Shopify, TikTok Shop and Amazon credentials (set by hand, never in code)"
}
