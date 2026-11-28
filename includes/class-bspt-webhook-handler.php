<?php
/**
 * Webhook handler for BotSpot cache invalidation
 *
 * Receives webhook events from locus-core and invalidates local transient cache.
 *
 * @link       https://bot.spot
 * @since      2.8.0
 *
 * @package    Bspt
 * @subpackage Bspt/includes
 */

if (!defined("WPINC")) {
    die();
}

/**
 * Handles incoming webhooks from locus-core.
 *
 * @since      2.8.0
 * @package    Bspt
 * @subpackage Bspt/includes
 */
class Bspt_Webhook_Handler
{
    /**
     * Version that last registered with core; maybe_register_after_update() compares it.
     */
    const REGISTERED_VERSION_OPTION = "bspt_registered_version";

    /**
     * wp-cron hook that registers once after the plugin version changes.
     */
    const REGISTER_AFTER_UPDATE_HOOK = "bspt_register_after_update";

    /**
     * Initialize the webhook handler.
     *
     * @since    2.8.0
     */
    public function __construct()
    {
        add_action("rest_api_init", [$this, "register_routes"]);
    }

    /**
     * Register REST API routes for webhook handling.
     *
     * Endpoint naming convention:
     * - Primary: bspt/v1/webhook (WordPress.org compliant prefix)
     * - Legacy:  botspot/v1/webhook, botspot-wp/v1/webhook (backwards compat)
     *
     * Legacy endpoints are public contracts for existing connected sites.
     * The platform registers webhooks using the site's REST URL at connection time;
     * changing the endpoint would break all existing installations until they reconnect.
     *
     * @since    2.8.0
     */
    public function register_routes()
    {
        // Primary route (WordPress.org compliant prefix)
        register_rest_route("bspt/v1", "/webhook", [
            "methods" => "POST",
            "callback" => [$this, "handle_webhook"],
            "permission_callback" => "__return_true",
        ]);
        // Legacy routes (backwards compatibility for existing connected sites)
        register_rest_route("botspot/v1", "/webhook", [
            "methods" => "POST",
            "callback" => [$this, "handle_webhook"],
            "permission_callback" => "__return_true",
        ]);
        register_rest_route("botspot-wp/v1", "/webhook", [
            "methods" => "POST",
            "callback" => [$this, "handle_webhook"],
            "permission_callback" => "__return_true",
        ]);
        // Remote trigger for force resync
        register_rest_route("bspt/v1", "/trigger-resync", [
            "methods" => "POST",
            "callback" => [$this, "handle_trigger_resync"],
            "permission_callback" => "__return_true",
        ]);
        // Core's pull sync calls these under the REST base of the registered
        // webhook URL, so sites without pretty permalinks work too.
        register_rest_route("bspt/v1", "/sync/inventory", [
            "methods" => "POST",
            "callback" => ["Bspt_Site_Sync", "handle_inventory"],
            "permission_callback" => "__return_true",
        ]);
        register_rest_route("bspt/v1", "/sync/render", [
            "methods" => "POST",
            "callback" => ["Bspt_Site_Sync", "handle_render"],
            "permission_callback" => "__return_true",
        ]);
    }

    /**
     * Handle incoming webhook request.
     *
     * @since    2.8.0
     * @param    WP_REST_Request    $request    The request object.
     * @return   WP_REST_Response               Response indicating success or failure.
     */
    public function handle_webhook(WP_REST_Request $request)
    {
        $payload = $request->get_body();
        $secret = get_option("bspt_webhook_secret", "");

        if (empty($secret)) {
            return new WP_REST_Response(["error" => "Webhook not configured"], 400);
        }

        if (!self::verify_signed_request($request, $secret)) {
            return new WP_REST_Response(["error" => "Invalid signature"], 401);
        }

        $data = json_decode($payload, true);
        if (!is_array($data)) {
            return new WP_REST_Response(["error" => "Invalid payload"], 400);
        }

        $event = isset($data["event"]) ? $data["event"] : "";

        if ($event === "appendix.updated") {
            $path = isset($data["data"]["path"]) ? $data["data"]["path"] : "";
            $lang = isset($data["data"]["lang"]) ? $data["data"]["lang"] : null;
            $content_hash = isset($data["data"]["content_hash"]) ? $data["data"]["content_hash"] : "";

            $this->invalidate_page_cache($path, $lang);

            do_action("bspt_cache_invalidated", $path, $lang, $content_hash);

            return new WP_REST_Response([
                "status" => "ok",
                "path" => $path,
                "lang" => $lang,
            ], 200);
        }

        if ($event === "settings.updated") {
            $settings = isset($data["data"]["settings"]) ? $data["data"]["settings"] : [];
            $site_domain = isset($data["data"]["site_domain"]) ? $data["data"]["site_domain"] : null;

            if (!self::payload_targets_this_site($site_domain)) {
                return new WP_REST_Response([
                    "status" => "ignored",
                    "event" => "settings.updated",
                    "reason" => "site_domain_mismatch",
                ], 200);
            }

            $this->handle_settings_updated($settings);

            do_action("bspt_settings_updated", $settings);

            return new WP_REST_Response([
                "status" => "ok",
                "event" => "settings.updated",
            ], 200);
        }

        // Dispatch content.* events to Bspt_Sync handler
        if (strpos($event, "content.") === 0) {
            return Bspt_Sync::handle_webhook($request);
        }

        return new WP_REST_Response(["status" => "ignored", "event" => $event], 200);
    }

    /**
     * Handle remote trigger resync request.
     *
     * Allows locus-core to remotely trigger a full content resync.
     * Authenticated via X-Webhook-Signature-V2 header using the shared webhook secret.
     *
     * @since    2.12.0
     * @param    WP_REST_Request    $request    The request object.
     * @return   WP_REST_Response               Response with sync results.
     */
    public function handle_trigger_resync(WP_REST_Request $request)
    {
        $secret = get_option("bspt_webhook_secret", "");

        if (empty($secret)) {
            return new WP_REST_Response(["error" => "Webhook not configured"], 400);
        }

        if (!self::verify_signed_request($request, $secret)) {
            return new WP_REST_Response(["error" => "Invalid signature"], 401);
        }

        $post_types = Bspt_Options::get("sync_post_types", ["post", "page"]);
        $post_ids = get_posts([
            "post_type" => $post_types,
            "post_status" => "publish",
            "posts_per_page" => -1,
            "fields" => "ids",
        ]);

        if (empty($post_ids)) {
            return new WP_REST_Response([
                "status" => "ok",
                "queued" => 0,
                "message" => "No posts to sync",
            ], 200);
        }

        Bspt_Options::set("force_resync_started_at", time());
        Bspt_Options::set("force_resync_total", count($post_ids));
        delete_transient("bspt_status_snapshot");

        $result = Bspt_Sync::bulk_sync();

        Bspt_Options::set("force_resync_finished_at", time());
        if ($result) {
            Bspt_Options::set("force_resync_succeeded", $result["processed"] ?? 0);
            Bspt_Options::set("force_resync_failed", $result["failed"] ?? 0);
        }

        if ($result === false) {
            return new WP_REST_Response([
                "error" => "Sync failed. Check error log for details",
            ], 500);
        }

        return new WP_REST_Response([
            "status" => "ok",
            "queued" => $result["processed"] ?? 0,
            "total" => $result["total"] ?? count($post_ids),
            "failed" => $result["failed"] ?? 0,
        ], 200);
    }

    /**
     * Verify a webhook request's timestamped signature.
     *
     * Requires X-Webhook-Signature-V2 = "sha256=" . HMAC-SHA256(secret,
     * "<X-Webhook-Timestamp>." . body) and a timestamp within 300 seconds of
     * this site's clock in either direction. Logs the reason on failure.
     *
     * The body-only X-Webhook-Signature is deliberately not accepted as a
     * fallback: a captured request could be replayed forever, and a fallback
     * would let an attacker strip the V2 header to reach it.
     *
     * @since    3.7.10
     * @param    WP_REST_Request    $request    The request object.
     * @param    string             $secret     Shared secret.
     * @param    int|null           $now        Current Unix time; defaults to time().
     * @return   bool                           True if the request is authentic and fresh.
     */
    public static function verify_signed_request($request, $secret, $now = null)
    {
        $signature = $request->get_header("X-Webhook-Signature-V2");
        $timestamp = $request->get_header("X-Webhook-Timestamp");

        if (empty($secret)) {
            return self::reject_signature("no webhook secret configured");
        }
        if (empty($signature)) {
            return self::reject_signature("missing V2 signature");
        }
        if (empty($timestamp)) {
            return self::reject_signature("missing timestamp");
        }

        // strtotime() accepts "now", "@123" and bare dates; the sender emits
        // one ISO-8601 shape, so accept only that.
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $timestamp)) {
            return self::reject_signature("unparseable timestamp");
        }
        try {
            $sent_at = (new DateTimeImmutable($timestamp))->getTimestamp();
        } catch (Exception $e) {
            return self::reject_signature("unparseable timestamp");
        }

        $now = $now === null ? time() : $now;
        if (abs($now - $sent_at) > 300) {
            return self::reject_signature("timestamp outside 300 second window");
        }

        $expected = "sha256=" . hash_hmac("sha256", $timestamp . "." . $request->get_body(), $secret);
        if (!hash_equals($expected, $signature)) {
            return self::reject_signature("V2 signature mismatch");
        }

        return true;
    }

    /**
     * Bspt_Logger::log_error() also writes the admin error store, which an
     * unauthenticated caller must not be able to fill or flood, so rejections
     * go to error_log only.
     */
    private static function reject_signature($reason)
    {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Rejections must reach the server log without touching the admin error store.
        error_log("[BotSpot WP] Webhook rejected: " . $reason);
        return false;
    }

    /**
     * Normalize API settings to WP option names with validation.
     *
     * @since    2.11.0
     * @param    array    $settings    Settings from API.
     * @return   array                 Normalized settings for wp_options.
     */
    private static function normalize_platform_settings($settings)
    {
        // BOT-348: this list held ["auto", "footer", "manual", "bottom_of_content"]
        // and silently dropped every other placement, so a dashboard change never
        // reached the site. Migrate instead of rejecting.
        $placement = isset($settings["placement_mode"]) ? $settings["placement_mode"] : null;
        $anchor = isset($settings["placement_anchor"]) ? $settings["placement_anchor"] : null;

        $normalized = [
            "sync_post_types" => isset($settings["sync_post_types"]) ? (array) $settings["sync_post_types"] : null,
            "inject_on_post_types" => isset($settings["output_post_types"]) ? (array) $settings["output_post_types"] : null,
            "appendix_enabled" => isset($settings["appendix_enabled"]) ? (bool) $settings["appendix_enabled"] : null,
            "jsonld_enabled" => isset($settings["jsonld_enabled"]) ? (bool) $settings["jsonld_enabled"] : null,
            "injection_position" => $placement !== null ? Bspt_Options::migrate_placement_value($placement) : null,
            "placement_anchor" => $anchor !== null
                ? Bspt_Options::sanitize_option_value("placement_anchor", $anchor)
                : null,
        ];

        return array_filter($normalized, function ($v) {
            return $v !== null;
        });
    }

    /**
     * Reduce a URL or bare domain to a comparable host.
     *
     * @since    3.6.0
     * @param    string    $value    A URL or a bare domain.
     * @return   string              Lowercased host without a "www." prefix.
     */
    private static function comparable_host($value)
    {
        $value = trim((string) $value);
        $host = wp_parse_url($value, PHP_URL_HOST);
        if (!is_string($host) || $host === "") {
            $host = $value;
        }
        $host = strtolower(rtrim($host, "."));
        if (strpos($host, "www.") === 0) {
            $host = substr($host, 4);
        }

        return $host;
    }

    /**
     * Whether a settings.updated payload belongs to this site.
     *
     * An org can register several WordPress sites against one tenant. A payload
     * that names a different site would overwrite this site's settings
     * (BOT-348). A payload with no site_domain comes from a core build that
     * predates the field, so it applies.
     *
     * @since    3.6.0
     * @param    string|null    $site_domain    Domain from the payload, or null.
     * @return   bool                           True when the event applies here.
     */
    private static function payload_targets_this_site($site_domain)
    {
        if ($site_domain === null || $site_domain === "") {
            return true;
        }

        return self::comparable_host($site_domain) === self::comparable_host(home_url());
    }

    /**
     * Handle settings updated webhook event.
     *
     * Updates platform-owned settings in wp_options and sets admin notice.
     *
     * @since    2.11.0
     * @param    array    $settings    Settings data from platform.
     */
    private function handle_settings_updated($settings)
    {
        $platform_settings = self::normalize_platform_settings($settings);

        if (empty($platform_settings)) {
            return;
        }

        $current = get_option("bspt_platform_settings", []);
        $updated = array_merge($current, $platform_settings);
        $updated["fetched_at"] = gmdate("c");

        update_option("bspt_platform_settings", $updated);

        foreach ($platform_settings as $key => $value) {
            Bspt_Options::set($key, $value);
        }

        set_transient("bspt_settings_updated_notice", true, 60 * 60 * 24);
    }

    /**
     * Invalidate cached appendix content for a page.
     *
     * Clears transients matching the cache key format used by Bspt_Content_Fetcher.
     *
     * @since    2.8.0
     * @param    string       $path    Page path (e.g., "/pricing").
     * @param    string|null  $lang    Language code or null to clear all variants.
     */
    private function invalidate_page_cache($path, $lang = null)
    {
        if ($lang) {
            $cache_key = "bspt_content_" . md5($path . "_" . $lang);
            delete_transient($cache_key);

            $jsonld_key = "bspt_jsonld_" . md5($path . "_" . $lang);
            delete_transient($jsonld_key);
        } else {
            global $wpdb;

            // phpcs:disable WordPress.DB.DirectDatabaseQuery -- content/JSON-LD cache invalidation keyed by content hash; deleting the underlying transient rows directly is the invalidation itself, so a cache read/write here would be circular. All dynamic input goes through $wpdb->prepare()/esc_like().
            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                    "_transient_bspt_content_" . $wpdb->esc_like(md5($path)) . "%",
                    "_transient_timeout_bspt_content_" . $wpdb->esc_like(md5($path)) . "%"
                )
            );

            $wpdb->query(
                $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                    "_transient_bspt_jsonld_" . $wpdb->esc_like(md5($path)) . "%",
                    "_transient_timeout_bspt_jsonld_" . $wpdb->esc_like(md5($path)) . "%"
                )
            );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery
        }
    }

    /**
     * HTTP status of the last register_webhook() call, 0 when none was made or
     * the request failed before a response. Lets a caller tell a rejected key
     * (401/403) from a conflict (409) or an outage.
     *
     * @var int
     */
    public static $last_register_status = 0;

    /**
     * Register this site as a WordPress integration with locus-core.
     *
     * Called during plugin activation or when the API key is first configured.
     *
     * Registers the site as well as the webhook. Core sets sites.source_type to
     * 'wordpress' here, before any content syncs. Ingest used to set it, which
     * left a site provisioned by the Account flow at the 'website' default
     * forever, and the Dashboard reads source_type to decide which integrations
     * are connected. A site with zero published posts stayed invisible (BOT-350).
     *
     * @since    2.8.0
     * @return   bool    True if registration succeeded.
     */
    public static function register_webhook()
    {
        self::$last_register_status = 0;
        $api_url = Bspt_Options::get_locus_api_url();
        $api_key = Bspt_Options::get("api_key");

        if (empty($api_key)) {
            return false;
        }

        $webhook_url = rest_url("botspot/v1/webhook");

        // Always (re)register with the server rather than trusting a locally
        // cached id: the server row can be deleted (env reset, cleanup) while the
        // plugin still holds a stale bspt_webhook_id, which previously caused the
        // plugin to believe it was registered when no row existed. The core
        // endpoint upserts by (org_id, domain) and (org_id, url), so this is
        // idempotent and returns the authoritative id + secret to re-sync locally.
        $response = wp_remote_post(
            rtrim($api_url, "/") . "/api/v1/integrations/wordpress/register",
            [
                "headers" => [
                    "X-API-Key" => $api_key,
                    "Content-Type" => "application/json",
                    "X-Plugin-Version" => self::plugin_version(),
                ],
                "body" => wp_json_encode([
                    "site_url" => home_url(),
                    "webhook_url" => $webhook_url,
                    "site_name" => get_bloginfo("name"),
                ]),
                "timeout" => 15,
            ]
        );

        if (is_wp_error($response)) {
            return false;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        self::$last_register_status = (int) $status_code;

        // A core older than the endpoint. The plugin updates on its own schedule,
        // so it reaches sites whose core has not been deployed yet.
        if (404 === $status_code) {
            return self::register_webhook_legacy($webhook_url);
        }

        // Another connector owns this domain. Retrying never clears it, and
        // overwriting would hide that integration from the Dashboard.
        if (409 === $status_code) {
            Bspt_Logger::log_error(
                "[WebhookHandler] " .
                    home_url() .
                    " is registered to another integration in bot.spot. " .
                    "Disconnect it there before connecting WordPress."
            );
            return false;
        }

        if (200 !== $status_code) {
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (
            !is_array($body) ||
            empty($body["webhook_id"]) ||
            empty($body["webhook_secret"])
        ) {
            return false;
        }

        update_option("bspt_webhook_id", $body["webhook_id"]);
        update_option("bspt_webhook_secret", $body["webhook_secret"]);
        Bspt_Options::set("connection_id", $body["webhook_id"]);

        if (!empty($body["site_id"])) {
            update_option("bspt_site_id", $body["site_id"]);
        }
        if (!empty($body["tenant_id"])) {
            Bspt_Options::set("tenant_id", $body["tenant_id"]);
        }

        update_option(self::REGISTERED_VERSION_OPTION, self::plugin_version());

        return true;
    }

    private static function plugin_version()
    {
        return defined("BSPT_VERSION") ? BSPT_VERSION : "unknown";
    }

    /**
     * Queue one registration when this version has not registered yet.
     *
     * An auto-update replaces the files without running the activation hook, so
     * until an admin clicks Connect or Test connection, core never learns the new
     * version and the site gets no connection row. Runs on every request; the
     * register call itself goes to wp-cron so no page view waits on core.
     *
     * @since 3.7.13
     */
    public static function maybe_register_after_update()
    {
        if (empty(Bspt_Options::get("api_key"))) {
            return;
        }
        if (get_option(self::REGISTERED_VERSION_OPTION) === self::plugin_version()) {
            return;
        }
        if (wp_next_scheduled(self::REGISTER_AFTER_UPDATE_HOOK)) {
            return;
        }
        wp_schedule_single_event(time(), self::REGISTER_AFTER_UPDATE_HOOK);
    }

    /**
     * wp-cron handler for REGISTER_AFTER_UPDATE_HOOK.
     *
     * An outage (no response, 429, 5xx) retries in an hour. Any other failure is
     * a rejected key or a domain another integration owns: retrying cannot clear
     * it, so this version is marked done and the admin's next Connect registers.
     *
     * @since 3.7.13
     */
    public static function register_after_update()
    {
        if (empty(Bspt_Options::get("api_key"))) {
            return;
        }
        if (self::register_webhook()) {
            // The legacy fallback succeeds without recording the version.
            update_option(self::REGISTERED_VERSION_OPTION, self::plugin_version());
            return;
        }
        $status = self::$last_register_status;
        if (0 === $status || 429 === $status || $status >= 500) {
            wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::REGISTER_AFTER_UPDATE_HOOK);
            return;
        }
        update_option(self::REGISTERED_VERSION_OPTION, self::plugin_version());
    }

    /**
     * Register the webhook alone, for a core without the register endpoint.
     *
     * Leaves sites.source_type untouched, so the Dashboard keeps showing no
     * WordPress integration until that core is deployed and the site reconnects.
     *
     * @since    3.7.0
     * @param    string    $webhook_url    The plugin's webhook receiver URL.
     * @return   bool                      True if registration succeeded.
     */
    private static function register_webhook_legacy($webhook_url)
    {
        $api_url = Bspt_Options::get_locus_api_url();
        $api_key = Bspt_Options::get("api_key");

        $response = wp_remote_post(rtrim($api_url, "/") . "/api/v1/webhooks", [
            "headers" => [
                "X-API-Key" => $api_key,
                "Content-Type" => "application/json",
            ],
            "body" => wp_json_encode([
                "url" => $webhook_url,
                "events" => ["appendix.updated", "settings.updated"],
                "name" => "WordPress: " . home_url(),
            ]),
            "timeout" => 15,
        ]);

        if (is_wp_error($response)) {
            return false;
        }

        if (201 !== wp_remote_retrieve_response_code($response)) {
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || empty($body["id"]) || empty($body["secret"])) {
            return false;
        }

        update_option("bspt_webhook_id", $body["id"]);
        update_option("bspt_webhook_secret", $body["secret"]);
        Bspt_Options::set("connection_id", $body["id"]);

        return true;
    }

    /**
     * Fetch platform settings from locus-core.
     *
     * Called during connection to sync platform-owned settings.
     *
     * @since    2.11.0
     * @return   array|false    Settings array on success, false on failure.
     */
    public static function fetch_platform_settings()
    {
        $api_url = Bspt_Options::get_locus_api_url();
        $api_key = Bspt_Options::get("api_key");

        if (empty($api_key)) {
            return false;
        }

        $response = wp_remote_get(rtrim($api_url, "/") . "/api/v1/wp/settings", [
            "headers" => [
                "X-API-Key" => $api_key,
                "X-Site-URL" => home_url(),
            ],
            "timeout" => 15,
        ]);

        if (is_wp_error($response)) {
            return false;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            if ($status_code === 404) {
                return self::bootstrap_platform_settings();
            }
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !isset($body["settings"])) {
            return false;
        }

        $settings = $body["settings"];
        $platform_settings = self::normalize_platform_settings($settings);

        // Apply platform values to local options, but do NOT write
        // bspt_platform_settings here: that option locks the settings UI to
        // read-only. Connecting must not lock the UI -- only an explicit
        // dashboard push (settings.updated -> handle_settings_updated) should.
        // See tab-settings.php:27 and d6ef514 (BOT-277).
        foreach ($platform_settings as $key => $value) {
            Bspt_Options::set($key, $value);
        }

        return $platform_settings;
    }

    /**
     * Push local settings to the platform after an admin save.
     *
     * Last write wins against the dashboard. The platform does not echo this
     * back as a settings.updated webhook, so no loop is possible.
     *
     * @since    3.6.0
     * @return   bool|null    True when the platform accepted the write, false
     *                        when the request was attempted and rejected, or
     *                        null when skipped because no API key is set (the
     *                        site is not connected yet -- not a failure).
     */
    public static function push_platform_settings()
    {
        $api_url = Bspt_Options::get_locus_api_url();
        $api_key = Bspt_Options::get("api_key");

        if (empty($api_key)) {
            return null;
        }

        $settings = [
            "sync_post_types" => Bspt_Options::get("sync_post_types"),
            "output_post_types" => Bspt_Options::get("inject_on_post_types"),
            "appendix_enabled" => (bool) Bspt_Options::get("appendix_enabled"),
            "jsonld_enabled" => (bool) Bspt_Options::get("jsonld_enabled"),
            "placement_mode" => Bspt_Options::get("injection_position"),
            "placement_anchor" => Bspt_Options::get("placement_anchor"),
        ];

        $response = wp_remote_request(rtrim($api_url, "/") . "/api/v1/wp/settings", [
            "method" => "PUT",
            "headers" => [
                "X-API-Key" => $api_key,
                "X-Site-URL" => home_url(),
                "Content-Type" => "application/json",
            ],
            "body" => wp_json_encode(["settings" => $settings]),
            "timeout" => 15,
        ]);

        if (is_wp_error($response)) {
            return false;
        }

        return wp_remote_retrieve_response_code($response) === 200;
    }

    /**
     * Bootstrap platform settings from current local settings.
     *
     * Called when platform has no settings for this site (first-time migration).
     * Idempotent: if settings already exist on platform, returns existing without overwrite.
     *
     * @since    2.11.0
     * @return   array|false    Settings array on success, false on failure.
     */
    private static function bootstrap_platform_settings()
    {
        $api_url = Bspt_Options::get_locus_api_url();
        $api_key = Bspt_Options::get("api_key");

        $local_settings = [
            "sync_post_types" => Bspt_Options::get("sync_post_types"),
            "output_post_types" => Bspt_Options::get("inject_on_post_types"),
            "appendix_enabled" => Bspt_Options::get("appendix_enabled"),
            "jsonld_enabled" => Bspt_Options::get("jsonld_enabled"),
            "placement_mode" => Bspt_Options::get("injection_position"),
        ];

        $response = wp_remote_post(rtrim($api_url, "/") . "/api/v1/wp/settings/bootstrap", [
            "headers" => [
                "X-API-Key" => $api_key,
                "X-Site-URL" => home_url(),
                "Content-Type" => "application/json",
            ],
            "body" => wp_json_encode(["settings" => $local_settings]),
            "timeout" => 15,
        ]);

        if (is_wp_error($response)) {
            return false;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code !== 200 && $status_code !== 201) {
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $api_settings = isset($body["settings"]) ? $body["settings"] : [];

        $local_normalized = [
            "sync_post_types" => $local_settings["sync_post_types"],
            "inject_on_post_types" => $local_settings["output_post_types"],
            "appendix_enabled" => $local_settings["appendix_enabled"],
            "jsonld_enabled" => $local_settings["jsonld_enabled"],
            "injection_position" => $local_settings["placement_mode"],
        ];

        $platform_settings = array_merge($local_normalized, self::normalize_platform_settings($api_settings));

        // Do NOT write bspt_platform_settings here (see fetch_platform_settings):
        // bootstrapping on connect must not lock the settings UI to read-only.
        update_option("bspt_local_settings_backup", $local_settings);

        return $platform_settings;
    }

    /**
     * Deregister webhook from locus-core.
     *
     * Called during plugin deactivation.
     *
     * @since    2.8.0
     */
    public static function deregister_webhook()
    {
        $api_url = Bspt_Options::get_locus_api_url();
        $api_key = Bspt_Options::get("api_key");
        $webhook_id = get_option("bspt_webhook_id", "");

        if (!empty($webhook_id) && !empty($api_key)) {
            wp_remote_request(rtrim($api_url, "/") . "/api/v1/webhooks/" . $webhook_id, [
                "method" => "DELETE",
                "headers" => [
                    "X-API-Key" => $api_key,
                ],
                "timeout" => 10,
            ]);
        }

        delete_option("bspt_webhook_id");
        delete_option("bspt_webhook_secret");
    }
}
