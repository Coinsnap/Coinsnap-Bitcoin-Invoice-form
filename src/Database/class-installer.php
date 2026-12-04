<?php
/**
 * DB installer.
 *
 * @package bitcoin-invoice-form
 */

declare(strict_types=1);
namespace CoinsnapBIF\Database;
use CoinsnapBIF\CoinsnapBIF_Constants;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Database table installer and utilities.
 */
class Installer {

    /** Schema and data version: '2' = payment_invoice_id index and coinsnap-core amount records for open invoices. */
    public const DB_VERSION = '2';

    /** Option holding the version the site's data is at (absent before the move to coinsnap-core). */
    public const VERSION_OPTION = 'coinsnapbif_db_version';

    /** Option holding the last row id given an amount record, while the upgrade runs over several requests. */
    public const CURSOR_OPTION = 'coinsnapbif_upgrade_cursor';

    /** Rows handled per request by the upgrade. */
    public const BATCH = 500;

    /**
     * Get invoices table name with prefix.
     *
     * @param \wpdb|null $wpdb_param Optional wpdb instance.
     * @return string Table name.
     */
    public static function table_name( $wpdb_param = null ): string {
        global $wpdb;
        $db = $wpdb_param ? $wpdb_param : $wpdb;
        return $db->prefix . \CoinsnapBIF\CoinsnapBIF_Constants::INVOICES_TABLE_SUFFIX;
    }

    /**
     * Back-compat alias for camelCase method.
     *
     * @deprecated 0.2.0 Use table_name() instead.
     *
     * @param \wpdb|null $wpdb_param Optional wpdb instance.
     * @return string Table name.
     *
     * @phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
     */
    public static function tableName( $wpdb_param = null ): string { // phpcs:ignore Squiz.NamingConventions.ValidFunctionName.NotCamelCaps
	return self::table_name( $wpdb_param );
    }

    /**
     * Activation callback to create/update DB schema.
     */
    public static function activate(): void {
	global $wpdb;
	$table           = self::tableName( $wpdb );
	$charset_collate = $wpdb->get_charset_collate();

	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            form_id BIGINT UNSIGNED NOT NULL,
            transaction_id VARCHAR(190) NOT NULL,
            invoice_number VARCHAR(190) NULL,
            customer_name VARCHAR(190) NOT NULL,
            customer_email VARCHAR(190) NOT NULL,
            customer_company VARCHAR(190) NULL,
            amount DOUBLE NOT NULL,
            currency VARCHAR(10) NOT NULL,
            description TEXT NULL,
            payment_provider VARCHAR(50) NOT NULL,
            payment_invoice_id VARCHAR(190) NOT NULL,
            payment_status VARCHAR(20) NOT NULL DEFAULT 'unpaid',
            payment_url TEXT NULL,
            ip VARCHAR(64) NULL,
            user_agent TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY form_id (form_id),
            KEY transaction_id (transaction_id),
            KEY invoice_number (invoice_number),
            KEY customer_email (customer_email),
            KEY payment_status (payment_status),
            KEY payment_provider (payment_provider),
            KEY payment_invoice_id (payment_invoice_id)
        ) $charset_collate;";
        \dbDelta( $sql );
    }

    /**
     * Whether the data is at DB_VERSION (every open invoice of 1.1.x has core's amount record).
     */
    public static function upgrade_done(): bool {
        return version_compare( (string) get_option( self::VERSION_OPTION, '1' ), self::DB_VERSION, '>=' );
    }

    /**
     * Run the upgrade on plugins_loaded when the data is older than DB_VERSION and the running core can take
     * payments (it writes core's amount records). Until then no invoice is created and webhooks are refused.
     */
    public static function maybe_upgrade(): void {
        if ( self::upgrade_done() ) {
            return;
        }
        if ( ! function_exists( 'coinsnapbif_core_ok' ) || ! coinsnapbif_core_ok() ) {
            return;
        }
        self::upgrade();
    }

    /**
     * Upgrade from 1.1.x (own payment code) to coinsnap-core:
     * 1. dbDelta adds the index payment_invoice_id (not unique: rows of old versions are not checked for
     *    duplicates). The table keeps its form_id column; core is told so (source_column).
     * 2. Every unpaid or failed (expired, may still be paid late) row with an invoice ID gets core's amount
     *    record with the amount and currency it was created for, so core accepts its payment; core refuses a
     *    Settled invoice without a record. Rows are handled BATCH at a time, one batch per request.
     * 3. The log of 1.1.x (bif-<coinsnapbif_log_token>.log and its rotated copies) becomes core's log file, so the
     *    Logs page keeps its history; the token option is deleted. The folder keeps 1.1.x's web.config (IIS).
     * 4. The version option is set. Running it again after that changes nothing.
     */
    public static function upgrade(): void {
        global $wpdb;
        if ( version_compare( (string) get_option( self::VERSION_OPTION, '1' ), self::DB_VERSION, '>=' ) ) {
            return;
        }
        self::activate();

        $table  = self::table_name( $wpdb );
        $cursor = (int) get_option( self::CURSOR_OPTION, 0 );
        $wpdb->last_error = '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time upgrade.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, payment_invoice_id, amount, currency FROM %i WHERE id > %d AND payment_status IN ('unpaid','failed') AND payment_invoice_id <> '' ORDER BY id ASC LIMIT %d",
                $table,
                $cursor,
                self::BATCH
            )
        );
        if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
            return; // Not read: try again on the next request, never mark it done.
        }
        $core = coinsnapbif_core();
        foreach ( $rows as $row ) {
            \CoinsnapCore\Webhook\InvoiceCheck::record( $core, (string) $row->payment_invoice_id, sprintf( '%.8F', (float) $row->amount ), (string) $row->currency );
            $cursor = (int) $row->id;
        }
        if ( count( $rows ) >= self::BATCH ) {
            update_option( self::CURSOR_OPTION, $cursor, false );
            return;
        }
        self::adopt_old_log();
        delete_option( self::CURSOR_OPTION );
        update_option( self::VERSION_OPTION, self::DB_VERSION, true ); // Autoloaded: read on every request.
    }

    /**
     * Hand the log of 1.1.x over to core's logger (same folder, core's own random file name).
     */
    private static function adopt_old_log(): void {
        $logger = coinsnapbif_logger(); // Creates the folder with .htaccess and index.php.
        $dir    = dirname( $logger->get_log_file_path() );
        $token  = get_option( 'coinsnapbif_log_token' );
        if ( is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
            $new = $logger->get_log_file_path();
            foreach ( array( '', '.1', '.2', '.3', '.4', '.5' ) as $ext ) {
                $old = $dir . '/bif-' . $token . '.log' . $ext;
                if ( ! is_file( $old ) ) {
                    continue;
                }
                if ( ! file_exists( $new . $ext ) ) {
                    rename( $old, $new . $ext ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- same folder.
                } else {
                    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- local log files.
                    file_put_contents( $new . $ext, file_get_contents( $old ) . file_get_contents( $new . $ext ) );
                    wp_delete_file( $old );
                }
            }
        }
        delete_option( 'coinsnapbif_log_token' );
        if ( is_dir( $dir ) && ! file_exists( $dir . '/web.config' ) ) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- protects the log folder on IIS, as 1.1.x did.
            file_put_contents( $dir . '/web.config', "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n" );
        }
    }
}
