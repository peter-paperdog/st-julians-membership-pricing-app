<?php

namespace StJulians\PaymentLinks;

final class Schema
{
    public const VERSION = '4';
    public const VERSION_OPTION = 'stj_paylinks_schema_version';

    public static function requestsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'stj_payment_requests';
    }

    public static function refundsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'stj_payment_refunds';
    }

    public static function eventsTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'stj_payment_request_events';
    }

    public static function install(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $requests = self::requestsTable();
        $events = self::eventsTable();

        // Amounts are whole pence. One row is one payment request; it never has more than one provider link.
        dbDelta("CREATE TABLE {$requests} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  public_id varchar(32) NOT NULL,
  idempotency_key varchar(64) NOT NULL,
  pay_token varchar(64) NOT NULL,
  request_type varchar(32) NOT NULL,
  member_reference varchar(64) NOT NULL,
  member_name varchar(100) NOT NULL DEFAULT '',
  amount_pence int(10) unsigned NOT NULL,
  currency char(3) NOT NULL,
  email varchar(190) DEFAULT NULL,
  status varchar(20) NOT NULL,
  provider varchar(20) NOT NULL,
  provider_mode varchar(10) NOT NULL,
  provider_link_id varchar(128) DEFAULT NULL,
  provider_url varchar(1024) DEFAULT NULL,
  provider_payment_ref varchar(128) DEFAULT NULL,
  attempt smallint(5) unsigned NOT NULL DEFAULT 1,
  secretary_approved tinyint(1) NOT NULL DEFAULT 0,
  replaces_id bigint(20) unsigned DEFAULT NULL,
  created_by bigint(20) unsigned NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  locked_until datetime DEFAULT NULL,
  paid_at datetime DEFAULT NULL,
  cancelled_at datetime DEFAULT NULL,
  expires_at datetime DEFAULT NULL,
  refunded_pence int(10) unsigned NOT NULL DEFAULT 0,
  remind_at datetime DEFAULT NULL,
  reminded_at datetime DEFAULT NULL,
  last_error varchar(255) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY public_id (public_id),
  UNIQUE KEY idempotency_key (idempotency_key),
  UNIQUE KEY pay_token (pay_token),
  KEY member_lookup (request_type,member_reference),
  KEY provider_link (provider_link_id),
  KEY status (status),
  KEY expiry (status,expires_at),
  KEY reminder (status,remind_at)
) {$charset};");

        // One row per refund attempt. The idempotency key comes from the staff screen, so a double click
        // or a retry after an unclear provider response cannot refund twice.
        $refunds = self::refundsTable();
        dbDelta("CREATE TABLE {$refunds} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  request_id bigint(20) unsigned NOT NULL,
  idempotency_key varchar(80) NOT NULL,
  amount_pence int(10) unsigned NOT NULL,
  reason varchar(32) NOT NULL,
  note varchar(255) DEFAULT NULL,
  status varchar(20) NOT NULL,
  provider_refund_id varchar(128) DEFAULT NULL,
  created_by bigint(20) unsigned DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  last_error varchar(255) DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY idempotency_key (idempotency_key),
  UNIQUE KEY provider_refund_id (provider_refund_id),
  KEY request_id (request_id)
) {$charset};");

        dbDelta("CREATE TABLE {$events} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  request_id bigint(20) unsigned DEFAULT NULL,
  event varchar(48) NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  provider_event_id varchar(128) DEFAULT NULL,
  details text,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY provider_event_id (provider_event_id),
  KEY request_id (request_id)
) {$charset};");

        update_option(self::VERSION_OPTION, self::VERSION, false);
    }
}
