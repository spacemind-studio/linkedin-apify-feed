<?php
/**
 * Plugin Name: LinkedIn Apify Feed
 * Description: Displays latest LinkedIn posts fetched via Apify. Use shortcode [linkedin_feed].
 * Version: 1.0.0
 * Author: Damian
 * License: GPLv2 or later
 */

if (!defined('ABSPATH')) {
    exit;
}

class LinkedIn_Apify_Feed {
    private const OPTION_KEY = 'laf_settings';
    private const TRANSIENT_KEY = 'laf_cached_posts';
    private const CRON_HOOK = 'laf_refresh_feed_event';

    public function __construct() {
        add_action('admin_menu', [$this, 'register_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('init', [$this, 'ensure_cron_scheduled']);
        add_shortcode('linkedin_feed', [$this, 'render_shortcode']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_filter('cron_schedules', [$this, 'register_cron_interval']);
        add_action(self::CRON_HOOK, [$this, 'refresh_cache']);
        add_action('wp_ajax_laf_image_proxy', [$this, 'handle_image_proxy']);
        add_action('wp_ajax_nopriv_laf_image_proxy', [$this, 'handle_image_proxy']);
    }

    public function enqueue_assets(): void {
        $css_file = plugin_dir_path(__FILE__) . 'assets/linkedin-feed.css';
        $css_ver = file_exists($css_file) ? (string) filemtime($css_file) : '1.0.0';
        wp_register_style(
            'laf-styles',
            plugin_dir_url(__FILE__) . 'assets/linkedin-feed.css',
            [],
            $css_ver
        );
    }

    public function register_admin_menu(): void {
        add_options_page(
            'LinkedIn Apify Feed',
            'LinkedIn Apify Feed',
            'manage_options',
            'linkedin-apify-feed',
            [$this, 'render_settings_page']
        );
    }

    public function register_settings(): void {
        register_setting(
            'laf_settings_group',
            self::OPTION_KEY,
            [$this, 'sanitize_settings']
        );

        add_settings_section(
            'laf_main_section',
            'Apify API Configuration',
            function () {
                echo '<p>Provide your Apify token and choose Actor or Actor Task source used to scrape LinkedIn posts.</p>';
            },
            'linkedin-apify-feed'
        );

        add_settings_field(
            'laf_api_token',
            'Apify API Token',
            [$this, 'render_api_token_field'],
            'linkedin-apify-feed',
            'laf_main_section'
        );

        add_settings_field(
            'laf_source_type',
            'Apify source type',
            [$this, 'render_source_type_field'],
            'linkedin-apify-feed',
            'laf_main_section'
        );

        add_settings_field(
            'laf_resource_id',
            'Apify Actor/Task ID',
            [$this, 'render_resource_id_field'],
            'linkedin-apify-feed',
            'laf_main_section'
        );

        add_settings_field(
            'laf_actor_input_json',
            'Actor input JSON',
            [$this, 'render_actor_input_json_field'],
            'linkedin-apify-feed',
            'laf_main_section'
        );

        add_settings_field(
            'laf_default_limit',
            'Default posts limit',
            [$this, 'render_limit_field'],
            'linkedin-apify-feed',
            'laf_main_section'
        );

        add_settings_field(
            'laf_cache_minutes',
            'Cache duration (minutes)',
            [$this, 'render_cache_field'],
            'linkedin-apify-feed',
            'laf_main_section'
        );
    }

    public function sanitize_settings(array $input): array {
        $settings = $this->get_settings();

        $settings['api_token'] = isset($input['api_token']) ? sanitize_text_field($input['api_token']) : '';
        $source_type = isset($input['source_type']) ? sanitize_key($input['source_type']) : 'actor_task';
        $settings['source_type'] = in_array($source_type, ['actor_task', 'actor'], true) ? $source_type : 'actor_task';
        $settings['resource_id'] = isset($input['resource_id']) ? sanitize_text_field($input['resource_id']) : '';

        $raw_actor_input = isset($input['actor_input_json']) ? trim(wp_unslash((string) $input['actor_input_json'])) : '';
        if ($raw_actor_input !== '') {
            $decoded = json_decode($raw_actor_input, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $settings['actor_input_json'] = wp_json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } else {
                add_settings_error(
                    self::OPTION_KEY,
                    'laf_invalid_actor_json',
                    'Actor input JSON is invalid. Saved as empty input.',
                    'error'
                );
                $settings['actor_input_json'] = '';
            }
        } else {
            $settings['actor_input_json'] = '';
        }

        $limit = isset($input['default_limit']) ? intval($input['default_limit']) : 5;
        $settings['default_limit'] = max(1, min(20, $limit));

        $cache = isset($input['cache_minutes']) ? intval($input['cache_minutes']) : 720;
        $settings['cache_minutes'] = max(1, min(1440, $cache));

        $this->clear_cached_posts();

        return $settings;
    }

    private function get_settings(): array {
        $defaults = [
            'api_token' => '',
            'source_type' => 'actor_task',
            'resource_id' => '',
            'actor_input_json' => '',
            'default_limit' => 5,
            'cache_minutes' => 720,
        ];

        $settings = get_option(self::OPTION_KEY, []);

        if (!is_array($settings)) {
            return $defaults;
        }

        return wp_parse_args($settings, $defaults);
    }

    public function render_settings_page(): void {
        if (!current_user_can('manage_options')) {
            return;
        }

        echo '<div class="wrap">';
        echo '<h1>LinkedIn Apify Feed</h1>';
        echo '<form method="post" action="options.php">';
        settings_fields('laf_settings_group');
        do_settings_sections('linkedin-apify-feed');
        submit_button();
        echo '</form>';
        echo '<hr />';
        echo '<p><strong>Shortcode:</strong> <code>[linkedin_feed]</code></p>';
        echo '<p>Optional params: <code>[linkedin_feed limit="6" show_date="1" show_link="1" cache_bust="0"]</code></p>';
        echo '</div>';
    }

    public function render_api_token_field(): void {
        $settings = $this->get_settings();
        printf(
            '<input type="password" name="%1$s[api_token]" value="%2$s" class="regular-text" autocomplete="off" />',
            esc_attr(self::OPTION_KEY),
            esc_attr($settings['api_token'])
        );
    }

    public function render_source_type_field(): void {
        $settings = $this->get_settings();
        $current = $settings['source_type'];
        echo '<select name="' . esc_attr(self::OPTION_KEY) . '[source_type]">';
        echo '<option value="actor_task"' . selected($current, 'actor_task', false) . '>Actor Task</option>';
        echo '<option value="actor"' . selected($current, 'actor', false) . '>Actor</option>';
        echo '</select>';
    }

    public function render_resource_id_field(): void {
        $settings = $this->get_settings();
        printf(
            '<input type="text" name="%1$s[resource_id]" value="%2$s" class="regular-text" />',
            esc_attr(self::OPTION_KEY),
            esc_attr($settings['resource_id'])
        );
        echo '<p class="description">For your link use Actor ID: <code>A3cAPGpwBEG8RJwse</code> and set source type to Actor.</p>';
    }

    public function render_actor_input_json_field(): void {
        $settings = $this->get_settings();
        printf(
            '<textarea name="%1$s[actor_input_json]" rows="8" class="large-text code" placeholder="%3$s">%2$s</textarea>',
            esc_attr(self::OPTION_KEY),
            esc_textarea($settings['actor_input_json']),
            esc_attr('{\"key\":\"value\"}')
        );
        echo '<p class="description">Used only in Actor mode. Paste JSON from Apify Actor input.</p>';
    }

    public function render_limit_field(): void {
        $settings = $this->get_settings();
        printf(
            '<input type="number" min="1" max="20" name="%1$s[default_limit]" value="%2$d" />',
            esc_attr(self::OPTION_KEY),
            intval($settings['default_limit'])
        );
    }

    public function render_cache_field(): void {
        $settings = $this->get_settings();
        printf(
            '<input type="number" min="1" max="1440" name="%1$s[cache_minutes]" value="%2$d" />',
            esc_attr(self::OPTION_KEY),
            intval($settings['cache_minutes'])
        );
        echo '<p class="description">Recommended: 720 (12 hours).</p>';
    }

    public static function activate(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time(), 'laf_every_12_hours', self::CRON_HOOK);
        }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    public function register_cron_interval(array $schedules): array {
        if (!isset($schedules['laf_every_12_hours'])) {
            $schedules['laf_every_12_hours'] = [
                'interval' => 12 * HOUR_IN_SECONDS,
                'display' => __('Every 12 Hours', 'linkedin-apify-feed'),
            ];
        }

        return $schedules;
    }

    public function refresh_cache(): void {
        $settings = $this->get_settings();
        $limit = max(1, min(20, intval($settings['default_limit'])));
        $this->fetch_posts($limit, true);
    }

    public function ensure_cron_scheduled(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time(), 'laf_every_12_hours', self::CRON_HOOK);
        }
    }

    private function clear_cached_posts(): void {
        for ($limit = 1; $limit <= 20; $limit++) {
            delete_transient(self::TRANSIENT_KEY . '_' . $limit);
        }
    }

    public function render_shortcode(array $atts = []): string {
        wp_enqueue_style('laf-styles');

        $settings = $this->get_settings();

        $atts = shortcode_atts([
            'limit' => $settings['default_limit'],
            'show_date' => '1',
            'show_link' => '1',
            'cache_bust' => '0',
        ], $atts, 'linkedin_feed');

        $limit = max(1, min(20, intval($atts['limit'])));
        $show_date = in_array((string) $atts['show_date'], ['1', 'true', 'yes'], true);
        $show_link = in_array((string) $atts['show_link'], ['1', 'true', 'yes'], true);
        $cache_bust = in_array((string) $atts['cache_bust'], ['1', 'true', 'yes'], true);

        $posts = $this->fetch_posts($limit, $cache_bust);

        if (is_wp_error($posts)) {
            return '<div class="laf-error">' . esc_html($posts->get_error_message()) . '</div>';
        }

        if (empty($posts)) {
            return '<div class="laf-empty">No LinkedIn posts found.</div>';
        }

        $posts = $this->sort_posts_newest_first($posts);
        $link_label = $this->get_link_label();

        $html = '<div class="laf-feed">';

        foreach ($posts as $post) {
            $text = $this->extract_text($post);
            $url = $this->extract_url($post);
            $date = $this->extract_date($post);
            $images = $this->extract_image_urls($post);
            $author_name = $this->extract_author_name($post);
            $author_info = $this->extract_author_info($post);
            $author_avatar = $this->extract_author_avatar($post);
            $relative_time = $this->extract_relative_time($post, $date);
            $excerpt = $this->build_excerpt($text);

            $html .= '<article class="laf-item">';
            $html .= '<header class="laf-head">';
            if ($author_avatar) {
                $avatar_src = $this->get_proxied_image_url($author_avatar);
                $html .= '<img class="laf-avatar" src="' . esc_url($avatar_src) . '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer" />';
            } else {
                $html .= '<span class="laf-avatar laf-avatar-fallback" aria-hidden="true"></span>';
            }

            $html .= '<div class="laf-author">';
            $html .= '<strong class="laf-author-name">' . esc_html($author_name ?: 'LinkedIn') . '</strong>';
            if ($author_info) {
                $html .= '<span class="laf-author-info">' . esc_html($author_info) . '</span>';
            }
            if ($show_date && $relative_time) {
                $html .= '<time class="laf-author-time" datetime="' . esc_attr($date ?: '') . '">' . esc_html($relative_time) . '</time>';
            }
            $html .= '</div>';
            $html .= '</header>';

            $html .= '<div class="laf-text"><p>' . esc_html($excerpt ?: 'No post text provided.') . '</p></div>';

            if (!empty($images)) {
                $gallery_class = 'laf-media';
                if (count($images) > 1) {
                    $gallery_class .= ' laf-media-grid';
                }
                $html .= '<div class="' . esc_attr($gallery_class) . '">';
                foreach ($images as $image_url) {
                    $image_src = $this->get_proxied_image_url($image_url);
                    if ($url) {
                        $html .= '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">';
                    }
                    $html .= '<img class="laf-thumb" src="' . esc_url($image_src) . '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer" />';
                    if ($url) {
                        $html .= '</a>';
                    }
                }
                $html .= '</div>';
            }

            if ($show_link && $url) {
                $html .= '<p class="laf-link-wrap">';
                $html .= '<a class="laf-link" href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($link_label) . '</a>';
                $html .= '</p>';
            }

            $html .= '</article>';
        }

        $html .= '</div>';

        return $html;
    }

    private function fetch_posts(int $limit, bool $cache_bust = false) {
        $settings = $this->get_settings();

        if (empty($settings['api_token']) || empty($settings['resource_id'])) {
            return new WP_Error('laf_missing_settings', 'Configure Apify token and Actor/Task ID in Settings > LinkedIn Apify Feed.');
        }

        $cache_key = self::TRANSIENT_KEY . '_' . $limit;

        if (!$cache_bust) {
            $cached = get_transient($cache_key);
            if (is_string($cached) && $cached !== '') {
                $decoded_cached = json_decode($cached, true);
                if (is_array($decoded_cached)) {
                    return $decoded_cached;
                }
            }
            if (is_array($cached)) {
                return $cached;
            }
        }

        $source_type = $settings['source_type'] ?? 'actor_task';
        if ($source_type === 'actor') {
            $url = sprintf(
                'https://api.apify.com/v2/acts/%1$s/run-sync-get-dataset-items?token=%2$s&clean=true&limit=%3$d&desc=true',
                rawurlencode($settings['resource_id']),
                rawurlencode($settings['api_token']),
                $limit
            );
        } else {
            $url = sprintf(
                'https://api.apify.com/v2/actor-tasks/%1$s/run-sync-get-dataset-items?token=%2$s&clean=true&limit=%3$d&desc=true',
                rawurlencode($settings['resource_id']),
                rawurlencode($settings['api_token']),
                $limit
            );
        }

        $request_args = [
            'timeout' => 60,
            'headers' => [
                'Accept' => 'application/json',
            ],
        ];

        if ($source_type === 'actor' && !empty($settings['actor_input_json'])) {
            $decoded_input = json_decode($settings['actor_input_json'], true);
            if (is_array($decoded_input)) {
                $request_args['headers']['Content-Type'] = 'application/json';
                $request_args['body'] = wp_json_encode($decoded_input);
            }
        }

        $response = wp_remote_post($url, $request_args);

        if (is_wp_error($response)) {
            return new WP_Error('laf_http_error', 'Cannot connect to Apify API: ' . $response->get_error_message());
        }

        $status = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($status < 200 || $status >= 300) {
            $message = 'Apify API error (HTTP ' . $status . ').';
            if ($body) {
                $decoded_error = json_decode($body, true);
                if (is_array($decoded_error) && !empty($decoded_error['error']['message'])) {
                    $message .= ' ' . sanitize_text_field($decoded_error['error']['message']);
                }
            }
            return new WP_Error('laf_apify_error', $message);
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            return new WP_Error('laf_invalid_response', 'Invalid Apify response. Expected JSON array of posts.');
        }

        // Store escaped JSON in transient to avoid emoji corruption on DBs without utf8mb4.
        $encoded_for_cache = wp_json_encode($data);
        if (is_string($encoded_for_cache)) {
            set_transient($cache_key, $encoded_for_cache, intval($settings['cache_minutes']) * MINUTE_IN_SECONDS);
        } else {
            set_transient($cache_key, $data, intval($settings['cache_minutes']) * MINUTE_IN_SECONDS);
        }

        return $data;
    }

    private function extract_text(array $item): string {
        $candidates = [
            $item['text'] ?? null,
            $item['postText'] ?? null,
            $item['content'] ?? null,
            $item['description'] ?? null,
            $item['commentary'] ?? null,
            $item['title'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    private function extract_url(array $item): string {
        $candidates = [
            $item['url'] ?? null,
            $item['postUrl'] ?? null,
            $item['postLink'] ?? null,
            $item['shareUrl'] ?? null,
            $item['linkedinUrl'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)) {
                return $candidate;
            }
        }

        return '';
    }

    private function extract_date(array $item): string {
        $candidates = [
            $item['postedAtISO'] ?? null,
            $item['timestamp'] ?? null,
            $item['postedAt']['timestamp'] ?? null,
            $item['postedAt']['date'] ?? null,
            $item['postedAt'] ?? null,
            $item['date'] ?? null,
            $item['createdAt'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate)) {
                $candidate = gmdate('c', $this->normalize_timestamp((int) $candidate));
            }

            if (is_string($candidate) && strtotime($candidate) !== false) {
                return gmdate('c', strtotime($candidate));
            }
        }

        return '';
    }

    private function extract_image_urls(array $item): array {
        $urls = [];

        if (!empty($item['postImages']) && is_array($item['postImages'])) {
            foreach ($item['postImages'] as $image) {
                if (is_array($image) && !empty($image['url']) && is_string($image['url']) && filter_var($image['url'], FILTER_VALIDATE_URL)) {
                    $urls[] = $image['url'];
                }
            }
        }

        $direct_candidates = [
            $item['image'] ?? null,
            $item['imageUrl'] ?? null,
            $item['thumbnail'] ?? null,
            $item['thumbnailUrl'] ?? null,
            $item['displayImage'] ?? null,
            $item['displayImageUrl'] ?? null,
            $item['contentImage'] ?? null,
            $item['contentImageUrl'] ?? null,
        ];

        foreach ($direct_candidates as $candidate) {
            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)) {
                $urls[] = $candidate;
            }
        }

        $nested_candidates = [
            $item['postImages'] ?? null,
            $item['images'] ?? null,
            $item['imageUrls'] ?? null,
            $item['media'] ?? null,
            $item['mediaUrls'] ?? null,
            $item['attachments'] ?? null,
        ];

        foreach ($nested_candidates as $candidate) {
            $found_urls = $this->find_urls_in_value($candidate);
            if (!empty($found_urls)) {
                $urls = array_merge($urls, $found_urls);
            }
        }

        $urls = array_values(array_unique($urls));
        if (empty($urls)) {
            return [];
        }

        return array_slice($urls, 0, 4);
    }

    private function find_urls_in_value($value): array {
        $found = [];
        if (is_string($value) && $this->is_likely_image_url($value)) {
            $found[] = $value;
            return $found;
        }

        if (!is_array($value)) {
            return [];
        }

        foreach ($value as $entry) {
            if (is_string($entry) && $this->is_likely_image_url($entry)) {
                $found[] = $entry;
            }

            if (is_array($entry)) {
                $common_keys = ['url', 'src', 'image', 'imageUrl', 'thumbnail', 'thumbnailUrl'];
                foreach ($common_keys as $key) {
                    if (!empty($entry[$key]) && is_string($entry[$key]) && $this->is_likely_image_url($entry[$key])) {
                        $found[] = $entry[$key];
                    }
                }

                $found = array_merge($found, $this->find_urls_in_value($entry));
            }
        }

        return $found;
    }

    private function sort_posts_newest_first(array $posts): array {
        $decorated = [];

        foreach ($posts as $index => $post) {
            $timestamp = 0;
            if (is_array($post)) {
                $date = $this->extract_date($post);
                if ($date) {
                    $parsed = strtotime($date);
                    if ($parsed !== false) {
                        $timestamp = (int) $parsed;
                    }
                }
            }

            $decorated[] = [
                'index' => $index,
                'timestamp' => $timestamp,
                'post' => $post,
            ];
        }

        usort($decorated, static function (array $a, array $b): int {
            if ($a['timestamp'] === $b['timestamp']) {
                return $a['index'] <=> $b['index'];
            }

            return $b['timestamp'] <=> $a['timestamp'];
        });

        return array_map(static function (array $row) {
            return $row['post'];
        }, $decorated);
    }

    private function get_link_label(): string {
        if (function_exists('pll_current_language')) {
            $lang = (string) pll_current_language('slug');
            if (strpos($lang, 'pl') === 0) {
                return 'Zobacz na LinkedIn';
            }
            return 'Read on LinkedIn';
        }

        $locale = get_locale();
        if (is_string($locale) && strpos(strtolower($locale), 'pl') === 0) {
            return 'Zobacz na LinkedIn';
        }

        return 'Read on LinkedIn';
    }

    private function normalize_timestamp(int $timestamp): int {
        if ($timestamp > 9999999999) {
            return (int) floor($timestamp / 1000);
        }

        return $timestamp;
    }

    private function extract_author_name(array $item): string {
        $candidates = [
            $item['author']['name'] ?? null,
            $item['authorName'] ?? null,
            $item['companyName'] ?? null,
            $item['pageName'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    private function extract_author_info(array $item): string {
        $candidates = [
            $item['author']['info'] ?? null,
            $item['authorInfo'] ?? null,
            $item['followers'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    private function extract_author_avatar(array $item): string {
        $candidates = [
            $item['author']['avatar']['url'] ?? null,
            $item['author']['image']['url'] ?? null,
            $item['author']['avatarUrl'] ?? null,
            $item['authorAvatar'] ?? null,
            $item['avatar'] ?? null,
            $item['logo'] ?? null,
            $item['logoUrl'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && filter_var($candidate, FILTER_VALIDATE_URL)) {
                return $candidate;
            }
        }

        return '';
    }

    private function extract_relative_time(array $item, string $iso_date = ''): string {
        $candidates = [
            $item['postedAt']['postedAgoShort'] ?? null,
            $item['postedAgoShort'] ?? null,
            $item['postedAt']['postedAgoText'] ?? null,
            $item['postedAgo'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        if ($iso_date) {
            $timestamp = strtotime($iso_date);
            if ($timestamp !== false) {
                return human_time_diff($timestamp, current_time('timestamp')) . ' ago';
            }
        }

        return '';
    }

    private function build_excerpt(string $text): string {
        $text = wp_check_invalid_utf8($text, true);
        if ($text === '') {
            return '';
        }

        $text = str_replace("\xC2\xA0", ' ', $text);
        $text = trim(preg_replace('/\\s+/u', ' ', $text));

        if ($text === '') {
            return '';
        }

        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($text, 'UTF-8') <= 320) {
                return $text;
            }
            return rtrim(mb_substr($text, 0, 320, 'UTF-8')) . '...';
        }

        if (strlen($text) <= 320) {
            return $text;
        }

        return rtrim(substr($text, 0, 320)) . '...';
    }

    private function is_likely_image_url(string $url): bool {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = wp_parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $host = isset($parts['host']) ? strtolower($parts['host']) : '';
        $path = isset($parts['path']) ? strtolower($parts['path']) : '';

        // Prefer real media hosts and obvious image endpoints.
        $is_media_host = strpos($host, 'media.licdn.com') !== false || strpos($host, 'licdn.com') !== false;
        $has_image_extension = (bool) preg_match('/\\.(jpg|jpeg|png|webp|gif|bmp|svg)$/i', $path);
        $is_linkedin_image_path = strpos($path, '/dms/image/') !== false || strpos($path, '/image/') !== false;

        if ($is_media_host && ($is_linkedin_image_path || $has_image_extension)) {
            return true;
        }

        return $has_image_extension;
    }

    private function get_proxied_image_url(string $url): string {
        return add_query_arg(
            [
                'action' => 'laf_image_proxy',
                'url' => rawurlencode($url),
            ],
            admin_url('admin-ajax.php')
        );
    }

    public function handle_image_proxy(): void {
        $raw = isset($_GET['url']) ? wp_unslash((string) $_GET['url']) : '';
        $url = rawurldecode($raw);

        if (!$this->is_likely_image_url($url)) {
            status_header(400);
            exit;
        }

        $host = wp_parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || (strpos($host, 'licdn.com') === false && strpos($host, 'linkedin.com') === false)) {
            status_header(403);
            exit;
        }

        $response = wp_safe_remote_get($url, [
            'timeout' => 20,
            'redirection' => 3,
            'headers' => [
                'Accept' => 'image/*,*/*;q=0.8',
                'User-Agent' => 'WordPress/' . get_bloginfo('version') . '; ' . home_url('/'),
            ],
        ]);

        if (is_wp_error($response)) {
            status_header(502);
            exit;
        }

        $status = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $content_type = wp_remote_retrieve_header($response, 'content-type');

        if ($status < 200 || $status >= 300 || $body === '') {
            status_header(404);
            exit;
        }

        if (!is_string($content_type) || strpos($content_type, 'image/') !== 0) {
            $content_type = 'image/jpeg';
        }

        header('Content-Type: ' . $content_type);
        header('Cache-Control: public, max-age=3600');
        echo $body;
        exit;
    }
}

register_activation_hook(__FILE__, ['LinkedIn_Apify_Feed', 'activate']);
register_deactivation_hook(__FILE__, ['LinkedIn_Apify_Feed', 'deactivate']);

new LinkedIn_Apify_Feed();
