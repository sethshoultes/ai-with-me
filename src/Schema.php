<?php
/**
 * Database schema.
 *
 * @package AIWithMe
 */

namespace AIWithMe;

defined( 'ABSPATH' ) || exit;

final class Schema {

	public const VERSION = 11;

	/** Back-off after an upgrade that could not finish, so a broken schema is not rebuilt on every request. */
	private const RETRY_AFTER = 5 * MINUTE_IN_SECONDS;

	/**
	 * CREATE TABLE statements keyed by full table name.
	 *
	 * @param string $prefix  Table prefix, normally $wpdb->prefix.
	 * @param string $collate Charset/collate clause.
	 * @return array<string,string>
	 */
	public static function tables( string $prefix, string $collate ): array {
		$p = $prefix . Plugin::PREFIX;
		// Keys compare exactly (Acme/... and acme/... are two plugins), in the site's own charset.
		$bin = '' === (string) $GLOBALS['wpdb']->charset ? '' : ' COLLATE ' . $GLOBALS['wpdb']->charset . '_bin';

		return array(
			$p . 'clients'         => "CREATE TABLE {$p}clients (
  client_id varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  client_name varchar(100) NOT NULL,
  redirect_uris text NOT NULL,
  auth_method varchar(32) NOT NULL,
  secret_hash char(64) NULL,
  source varchar(8) NOT NULL,
  created_at datetime NOT NULL,
  last_used datetime NULL,
  PRIMARY KEY  (client_id)
) {$collate};",
			$p . 'grants'          => "CREATE TABLE {$p}grants (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  client_id varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  client_name varchar(100) NOT NULL,
  abilities longtext NOT NULL,
  created_at datetime NOT NULL,
  last_used datetime NULL,
  revoked_at datetime NULL,
  publish_on datetime NULL,
  role varchar(20) NOT NULL,
  memory_levels longtext NOT NULL,
  settings_on datetime NULL,
  outside tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY user_id (user_id)
) {$collate};",
			// Each settings change by an AI app, and each undo of one (#177): written pending, then done after the option read back.
			$p . 'setting_changes' => "CREATE TABLE {$p}setting_changes (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  grant_id bigint(20) unsigned NOT NULL,
  client_name varchar(100) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  setting varchar(64) NOT NULL,
  from_value varchar(8) NOT NULL,
  to_value varchar(8) NOT NULL,
  undo_of bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  done_at datetime NULL,
  undone_at datetime NULL,
  PRIMARY KEY  (id),
  KEY undo_of (undo_of)
) {$collate};",
			// Each publish, schedule or unpublish by an AI app (#82): written pending, then done after the post changed.
			$p . 'publishes'       => "CREATE TABLE {$p}publishes (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  grant_id bigint(20) unsigned NOT NULL,
  client_name varchar(100) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  action varchar(10) NOT NULL,
  from_status varchar(20) NOT NULL,
  to_status varchar(20) NOT NULL,
  at datetime NULL,
  created_at datetime NOT NULL,
  done_at datetime NULL,
  undone_at datetime NULL,
  PRIMARY KEY  (id),
  KEY grant_post (grant_id,post_id),
  KEY user_id (user_id)
) {$collate};",
			$p . 'writes'          => "CREATE TABLE {$p}writes (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  grant_id bigint(20) unsigned NOT NULL,
  client_name varchar(100) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  action varchar(10) NOT NULL,
  prior longtext NULL,
  newest_rev bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  done_at datetime NULL,
  undone_at datetime NULL,
  PRIMARY KEY  (id),
  KEY user_id (user_id)
) {$collate};",
			$p . 'tokens'          => "CREATE TABLE {$p}tokens (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  grant_id bigint(20) unsigned NOT NULL,
  kind varchar(8) NOT NULL,
  token_hash char(64) NOT NULL,
  parent_id bigint(20) unsigned NULL,
  expires_at datetime NOT NULL,
  used_at datetime NULL,
  revoked tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY grant_id (grant_id),
  KEY parent_id (parent_id)
) {$collate};",
			// The store (Store\TablesStore). scope is `<plugin basename>|<feature id>`. One charset per table: TablesStore
			// writes with raw queries, and wpdb refuses non-ASCII text in a raw query on a table that mixes charsets.
			$p . 'records'         => "CREATE TABLE {$p}records (
  scope varchar(191){$bin} NOT NULL,
  id char(36){$bin} NOT NULL,
  rev char(32){$bin} NOT NULL DEFAULT '',
  owner bigint(20) unsigned NOT NULL,
  body longtext NOT NULL,
  fields longtext NOT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (scope,id),
  KEY scope_owner (scope,owner),
  KEY scope_updated (scope,updated_at),
  KEY owner (owner)
) {$collate};",
			$p . 'record_fields'   => "CREATE TABLE {$p}record_fields (
  scope varchar(191){$bin} NOT NULL,
  record_id char(36){$bin} NOT NULL,
  rev char(32){$bin} NOT NULL DEFAULT '',
  name varchar(32){$bin} NOT NULL,
  value varchar(191) NOT NULL,
  KEY lookup (scope(100),name,value(100)),
  KEY record (scope,record_id)
) {$collate};",
		);
	}

	/** On plugins_loaded: an in-place plugin update gets its upgrade without a reactivation. */
	public static function maybe_upgrade(): void {
		$version = Plugin::PREFIX . 'schema_version';
		$retry   = Plugin::PREFIX . 'schema_retry';
		if ( (int) get_option( $version ) >= self::VERSION || false !== get_transient( $retry ) ) {
			return;
		}
		self::install();
		if ( (int) get_option( $version ) < self::VERSION ) {
			set_transient( $retry, 1, self::RETRY_AFTER );
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( self::tables( $wpdb->prefix, $wpdb->get_charset_collate() ) as $sql ) {
			dbDelta( $sql );
		}
		// dbDelta compares a column's type but not its character set, so a table made before version 2 is changed here.
		if ( (int) get_option( Plugin::PREFIX . 'schema_version' ) < 2 ) {
			foreach ( array( 'clients', 'grants' ) as $t ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
				$ok = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY client_id varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL', $wpdb->prefix . Plugin::PREFIX . $t ) );
				if ( false === $ok ) {
					return; // Left unrecorded, so the next check tries again.
				}
			}
		}
		// Every table, setting_changes included: a person's Features save writes its record there.
		foreach ( array_keys( self::tables( $wpdb->prefix, '' ) ) as $table ) {
			// Case-insensitive: a server with lower_case_table_names answers in lower case.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( 0 !== strcasecmp( $table, (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) ) {
				return;
			}
		}
		$grants = $wpdb->prefix . Plugin::PREFIX . 'grants';
		// dbDelta reports no failed ALTER, and every token check reads publish_on, role, memory_levels, settings_on and
		// outside, so the version is recorded only with all five.
		foreach ( array( 'publish_on', 'role', 'memory_levels', 'settings_on', 'outside' ) as $column ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( null === $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $grants, $column ) ) ) {
				return;
			}
		}
		// Connections made before ceilings get administrator, which narrows nothing, so they keep working as they did.
		// A grant with an empty role is refused (Tokens::validate_access()), so this runs before the version is recorded.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( (int) get_option( Plugin::PREFIX . 'schema_version' ) < 5 && false === $wpdb->query( $wpdb->prepare( "UPDATE %i SET role = 'administrator' WHERE role = ''", $grants ) ) ) {
			return;
		}
		// Connections made before levels (#113) keep reading what they could, Public and Private, never Team. An empty list
		// would read as Public only (Levels::decode()), so this also runs before the version is recorded.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( (int) get_option( Plugin::PREFIX . 'schema_version' ) < 6 && false === $wpdb->query( $wpdb->prepare( "UPDATE %i SET memory_levels = %s WHERE memory_levels = ''", $grants, (string) wp_json_encode( OAuth\Levels::BACKFILL ) ) ) ) {
			return;
		}
		// #288: a grant opened at Allow before 9 (publish_on and created_at from one now()) closes; Let it publish opens one.
		if ( (int) get_option( Plugin::PREFIX . 'schema_version' ) < 9 && false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET publish_on = NULL WHERE publish_on = created_at', $grants ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		update_option( Plugin::PREFIX . 'schema_version', self::VERSION );
	}
}
