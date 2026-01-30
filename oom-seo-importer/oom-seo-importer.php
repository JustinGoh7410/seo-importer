<?php
/**
 * Plugin Name: OOm SEO Importer (Yoast + RankMath)
 * Description: Bulk import SEO title/description for posts/pages/terms for Yoast and RankMath. Skips paginated URLs (/page/2+ and ?paged=2+). Resolves objects by URL (post/page/term).
 * Version: 6.8
 * Author: OOm SEO
 */

if (!defined('ABSPATH')) exit;

class OOm_SEO_Importer {

    const LOG_OPTION_KEY = 'oom_seo_importer_last_log';

    public function __construct() {
        add_action('admin_menu', [$this, 'create_menu']);

        // Download / Clear last log
        add_action('admin_post_oom_seo_importer_download_log', [$this, 'download_log_csv']);
        add_action('admin_post_oom_seo_importer_clear_log', [$this, 'clear_log']);
    }

    public function create_menu() {
        add_menu_page(
            'OOm SEO Importer',
            'OOm SEO Importer',
            'manage_options',
            'oom-seo-importer',
            [$this, 'render_page'],
            'dashicons-shield',
            80
        );
    }

    public function render_page() {
        if (!current_user_can('manage_options')) wp_die('No permission.');

        $last = get_option(self::LOG_OPTION_KEY, []);
        ?>
        <div class="wrap">
            <h1>OOm SEO Importer (Yoast + RankMath)</h1>

            <p>
                CSV format: <code>URL, Meta Title, Meta Description</code><br>
                ✅ Skips pagination URLs like <code>/page/2/</code>, <code>/page/3/</code> …<br>
                ✅ Skips query pagination like <code>?paged=2</code> …<br>
                ✅ Resolves: Post/Page by URL + fallback page path; Terms by URL slug (forced taxonomy match when URL starts with taxonomy)<br>
                ✅ Writes SEO meta to: <strong>Yoast</strong> + <strong>RankMath</strong>
            </p>

            <form method="post" enctype="multipart/form-data" style="margin-top:16px;">
                <input type="file" name="seo_csv_file" accept=".csv" required>
                <?php wp_nonce_field('seo_import_action', 'seo_import_nonce'); ?>
                <input type="submit" name="submit_csv" class="button button-primary" value="Start Import">
            </form>

            <?php if (is_array($last) && !empty($last['rows'])) : ?>
                <?php
                    $download_url = wp_nonce_url(
                        admin_url('admin-post.php?action=oom_seo_importer_download_log'),
                        'oom_seo_importer_download_log'
                    );
                    $clear_url = wp_nonce_url(
                        admin_url('admin-post.php?action=oom_seo_importer_clear_log'),
                        'oom_seo_importer_clear_log'
                    );
                    $sum = isset($last['summary']) && is_array($last['summary']) ? $last['summary'] : [];
                ?>
                <p style="margin:12px 0 0;">
                    <a class="button button-secondary" href="<?php echo esc_url($download_url); ?>">
                        Download Last Import Log (CSV)
                    </a>
                    <a class="button" href="<?php echo esc_url($clear_url); ?>" style="margin-left:6px;">
                        Clear Log
                    </a>
                    <span style="margin-left:10px;color:#666;">
                        Last run: <code><?php echo esc_html($last['generated_at'] ?? ''); ?></code>
                        &nbsp;|&nbsp; OK: <strong><?php echo esc_html($sum['ok'] ?? 0); ?></strong>
                        FAIL: <strong><?php echo esc_html($sum['fail'] ?? 0); ?></strong>
                        SKIP: <strong><?php echo esc_html($sum['skip'] ?? 0); ?></strong>
                    </span>
                </p>
            <?php endif; ?>

            <hr>

            <?php
            if (isset($_POST['submit_csv']) && check_admin_referer('seo_import_action', 'seo_import_nonce')) {
                $this->process_csv();
            }
            ?>
        </div>
        <?php
    }

    /**
     * Main import
     */
    private function process_csv() {
        if (!current_user_can('manage_options')) {
            echo "<p style='color:red;'>Permission denied.</p>";
            return;
        }

        if (empty($_FILES['seo_csv_file']['tmp_name'])) {
            echo "<p style='color:red;'>No file uploaded.</p>";
            return;
        }

        $file_name = isset($_FILES['seo_csv_file']['name']) ? sanitize_file_name($_FILES['seo_csv_file']['name']) : '';
        if ($file_name && !preg_match('/\.csv$/i', $file_name)) {
            echo "<p style='color:red;'>Please upload a .csv file.</p>";
            return;
        }

        $file = fopen($_FILES['seo_csv_file']['tmp_name'], 'r');
        if (!$file) {
            echo "<p style='color:red;'>Cannot open uploaded file.</p>";
            return;
        }

        $delimiter = $this->detect_csv_delimiter($file);

        // Skip header
        $header = $this->fgetcsv_safe($file, $delimiter);
        if (is_array($header) && isset($header[0])) {
            $header[0] = $this->strip_bom($header[0]);
        }

        $row_num = 1; // header row
        $ok = 0; $fail = 0; $skip = 0;

        // Collect logs for CSV
        $logs = [];
        $run_started = current_time('mysql');

        echo '<div style="background:#fff; padding:16px; border:1px solid #ccd0d4; border-radius:8px; max-height:520px; overflow:auto;">';
        echo '<h2 style="margin:0 0 10px;">Import Log</h2>';
        echo '<p style="margin:0 0 10px; color:#666;">Detected delimiter: <code>' . esc_html($this->delimiter_label($delimiter)) . '</code></p>';

        echo '<table class="widefat striped" style="margin-top:10px;">';
        echo '<thead><tr>
                <th style="width:70px;">Row</th>
                <th>URL</th>
                <th style="width:110px;">Result</th>
                <th>Message</th>
              </tr></thead><tbody>';

        while (($row = $this->fgetcsv_safe($file, $delimiter)) !== false) {
            $row_num++;

            if (!$this->row_has_content($row)) continue;

            if (!is_array($row) || count($row) < 3) {
                $fail++;
                $this->log_and_echo($logs, $row_num, '', 'FAIL', 'CSV columns < 3', '', '');
                continue;
            }

            $url = $this->strip_bom(trim((string)$row[0]));
            $meta_title = isset($row[1]) ? (string)$row[1] : '';
            $meta_desc  = isset($row[2]) ? (string)$row[2] : '';

            // Sanitize early (so SKIP logs also have title/desc)
            $meta_title_s = sanitize_text_field($meta_title);
            $meta_desc_s  = sanitize_text_field($meta_desc);

            if ($url === '') {
                $fail++;
                $this->log_and_echo($logs, $row_num, '', 'FAIL', 'Empty URL', $meta_title_s, $meta_desc_s);
                continue;
            }

            $abs_url = $this->normalize_url($url);

            // --- Skip pagination page >= 2, normalize page/1 to base ---
            if (preg_match('#/page/(\d+)/?$#i', $abs_url, $m)) {
                $page_num = intval($m[1]);
                if ($page_num >= 2) {
                    $skip++;
                    $this->log_and_echo($logs, $row_num, $abs_url, 'SKIP', 'Pagination page >= 2 (skipped)', $meta_title_s, $meta_desc_s);
                    continue;
                }
                $abs_url = preg_replace('#/page/1/?$#i', '/', $abs_url);
            }

            // also skip query pagination ?paged=2+
            $paged = $this->get_query_int($abs_url, 'paged');
            if ($paged >= 2) {
                $skip++;
                $this->log_and_echo($logs, $row_num, $abs_url, 'SKIP', 'Query pagination paged >= 2 (skipped)', $meta_title_s, $meta_desc_s);
                continue;
            }
            if ($paged === 1) {
                $abs_url = $this->remove_query_arg_from_url($abs_url, 'paged');
            }

            $result = $this->find_smart_object($abs_url);

            if (!$result['found']) {
                $fail++;
                $this->log_and_echo($logs, $row_num, $abs_url, 'FAIL', 'Object not found (post/page/term)', $meta_title_s, $meta_desc_s);
                continue;
            }

            if ($result['type'] === 'post') {

                $this->update_post_seo_yoast_rankmath($result['id'], $meta_title_s, $meta_desc_s);

                $ok++;
                $this->log_and_echo(
                    $logs,
                    $row_num,
                    $abs_url,
                    'OK',
                    "POST ID {$result['id']} updated (Yoast + RankMath)",
                    $meta_title_s,
                    $meta_desc_s
                );

            } else {

                $taxonomy = isset($result['taxonomy']) ? (string) $result['taxonomy'] : '';
                $this->update_term_seo_yoast_rankmath($result['id'], $taxonomy, $meta_title_s, $meta_desc_s);

                $ok++;
                $tax_show = $taxonomy ? " tax={$taxonomy}" : '';
                $this->log_and_echo(
                    $logs,
                    $row_num,
                    $abs_url,
                    'OK',
                    "TERM ID {$result['id']}{$tax_show} updated (Yoast + RankMath)",
                    $meta_title_s,
                    $meta_desc_s
                );
            }
        }

        echo '</tbody></table>';
        echo "<p style='margin-top:12px;'><strong>Done.</strong> OK: {$ok} | FAIL: {$fail} | SKIP: {$skip}</p>";
        echo '</div>';

        fclose($file);

        // Save last log for CSV download
        update_option(self::LOG_OPTION_KEY, [
            'generated_at' => $run_started,
            'file_name'    => $file_name,
            'delimiter'    => $this->delimiter_label($delimiter),
            'summary'      => ['ok' => $ok, 'fail' => $fail, 'skip' => $skip],
            'rows'         => $logs,
        ]);
    }

    /**
     * Save log + echo table row (page shows message, CSV uses title/desc)
     */
    private function log_and_echo(&$logs, $row_num, $url, $status, $message, $meta_title = '', $meta_desc = '') {
        $logs[] = [
            'row'        => (int) $row_num,
            'url'        => (string) $url,
            'status'     => (string) $status,
            'meta_title' => (string) $meta_title,
            'meta_desc'  => (string) $meta_desc,
            'message'    => (string) $message, // page display only
        ];

        echo $this->render_log_row($row_num, $url, $status, $message);
    }

    /**
     * Download last import log as CSV (NO message, YES meta title/desc)
     */
    public function download_log_csv() {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('oom_seo_importer_download_log');

        $last = get_option(self::LOG_OPTION_KEY, []);
        if (!is_array($last) || empty($last['rows'])) {
            wp_die('No import logs found.');
        }

        $filename = 'oom-seo-import-log-' . date('Y-m-d-His') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $filename);

        $out = fopen('php://output', 'w');

        // meta rows (single column, no Source File)
        $sum = isset($last['summary']) && is_array($last['summary']) ? $last['summary'] : [];
        $meta_line = 'Generated At: ' . ($last['generated_at'] ?? '')
            . ' | Summary: OK=' . ($sum['ok'] ?? 0)
            . ', FAIL=' . ($sum['fail'] ?? 0)
            . ', SKIP=' . ($sum['skip'] ?? 0);

        fputcsv($out, [$meta_line]); // <-- one column only
        fputcsv($out, []); // blank line


        // CSV header (no message)
        fputcsv($out, ['Row', 'URL', 'Status', 'Meta Title', 'Meta Description']);

        foreach ($last['rows'] as $r) {
            fputcsv($out, [
                $r['row'] ?? '',
                $r['url'] ?? '',
                $r['status'] ?? '',
                $r['meta_title'] ?? '',
                $r['meta_desc'] ?? '',
            ]);
        }

        fclose($out);
        exit;
    }

    /**
     * Clear last log
     */
    public function clear_log() {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('oom_seo_importer_clear_log');

        delete_option(self::LOG_OPTION_KEY);
        wp_safe_redirect(admin_url('admin.php?page=oom-seo-importer'));
        exit;
    }

    /**
     * Yoast + RankMath: Post/Page SEO meta
     */
    private function update_post_seo_yoast_rankmath($post_id, $title, $desc) {
        $post_id = (int) $post_id;
        $title = (string) $title;
        $desc  = (string) $desc;

        // Yoast
        update_post_meta($post_id, '_yoast_wpseo_title', $title);
        update_post_meta($post_id, '_yoast_wpseo_metadesc', $desc);

        // RankMath
        update_post_meta($post_id, 'rank_math_title', $title);
        update_post_meta($post_id, 'rank_math_description', $desc);

        clean_post_cache($post_id);
    }

    /**
     * Yoast + RankMath: Term SEO meta
     */
    private function update_term_seo_yoast_rankmath($term_id, $taxonomy, $title, $desc) {
        if (!$taxonomy) return;

        $term_id = (int) $term_id;
        $taxonomy = (string) $taxonomy;
        $title = (string) $title;
        $desc  = (string) $desc;

        // Yoast (reliable)
        $this->update_yoast_term_meta($term_id, $taxonomy, $title, $desc);

        // RankMath (term meta)
        update_term_meta($term_id, 'rank_math_title', $title);
        update_term_meta($term_id, 'rank_math_description', $desc);

        clean_term_cache($term_id, $taxonomy);
    }

    /**
     * Update Yoast term SEO title/desc reliably.
     */
    private function update_yoast_term_meta($term_id, $taxonomy, $title, $desc) {
        if (!$taxonomy) return;

        $term_id = (int) $term_id;
        $taxonomy = (string) $taxonomy;
        $title = (string) $title;
        $desc  = (string) $desc;

        // 1) Yoast API (if available)
        if (class_exists('WPSEO_Taxonomy_Meta')) {
            WPSEO_Taxonomy_Meta::set_value($term_id, $taxonomy, 'title', $title);
            WPSEO_Taxonomy_Meta::set_value($term_id, $taxonomy, 'desc',  $desc);

            // Compatibility keys (some installs)
            WPSEO_Taxonomy_Meta::set_value($term_id, $taxonomy, 'wpseo_title', $title);
            WPSEO_Taxonomy_Meta::set_value($term_id, $taxonomy, 'wpseo_desc',  $desc);
        }

        // 2) Legacy option sync
        $opt = get_option('wpseo_taxonomy_meta');
        if (!is_array($opt)) $opt = [];
        if (!isset($opt[$taxonomy]) || !is_array($opt[$taxonomy])) $opt[$taxonomy] = [];
        if (!isset($opt[$taxonomy][$term_id]) || !is_array($opt[$taxonomy][$term_id])) $opt[$taxonomy][$term_id] = [];

        $opt[$taxonomy][$term_id]['title'] = $title;
        $opt[$taxonomy][$term_id]['desc']  = $desc;
        $opt[$taxonomy][$term_id]['wpseo_title'] = $title;
        $opt[$taxonomy][$term_id]['wpseo_desc']  = $desc;

        update_option('wpseo_taxonomy_meta', $opt);

        // Clear cache
        clean_term_cache($term_id, $taxonomy);

        // Touch term to simulate backend update (some setups need it)
        $term = get_term($term_id, $taxonomy);
        if ($term && !is_wp_error($term)) {
            wp_update_term($term_id, $taxonomy, [
                'name'        => $term->name,
                'slug'        => $term->slug,
                'description' => $term->description,
                'parent'      => (int) $term->parent,
            ]);
        }

        clean_term_cache($term_id, $taxonomy);
    }

    /**
     * Finder:
     * - Try url_to_postid
     * - If URL path is a page (including nested pages), match page by path
     * - If URL path matches /{taxonomy}/{slug}/, then ONLY search that taxonomy
     * - Else fallback to public taxonomies
     */
    private function find_smart_object($url) {

        // 1) Try WordPress resolver first
        $post_id = url_to_postid($url);
        if ($post_id > 0) {
            return ['found' => true, 'id' => (int)$post_id, 'type' => 'post', 'taxonomy' => ''];
        }

        // Parse path
        $path = parse_url(urldecode($url), PHP_URL_PATH);
        $path = $path ? trim($path, '/') : '';

        // 2) Try to match a PAGE by path (supports nested pages)
        if ($path !== '') {
            $page = get_page_by_path($path, OBJECT, 'page');
            if ($page && !is_wp_error($page)) {
                return ['found' => true, 'id' => (int)$page->ID, 'type' => 'post', 'taxonomy' => ''];
            }

            // also try last segment
            $parts = explode('/', $path);
            $last = sanitize_title(end($parts));
            if ($last) {
                $page2 = get_page_by_path($last, OBJECT, 'page');
                if ($page2 && !is_wp_error($page2)) {
                    return ['found' => true, 'id' => (int)$page2->ID, 'type' => 'post', 'taxonomy' => ''];
                }
            }
        }

        // 3) Term logic
        $parts = $path ? explode('/', $path) : [];

        $forced_tax = '';
        if (count($parts) >= 2) {
            $maybe_tax = sanitize_key($parts[0]);
            if ($maybe_tax && taxonomy_exists($maybe_tax)) {
                $forced_tax = $maybe_tax;
            }
        }

        $potential_slugs = [];
        $count = count($parts);
        if ($count >= 1) $potential_slugs[] = sanitize_title($parts[$count - 1]);
        if ($count >= 2) $potential_slugs[] = sanitize_title($parts[$count - 2]);

        $taxonomies = $forced_tax ? [$forced_tax] : get_taxonomies(['public' => true], 'names');

        foreach ($potential_slugs as $slug) {
            if (!$slug) continue;
            foreach ($taxonomies as $tax) {
                $term = get_term_by('slug', $slug, $tax);
                if ($term && !is_wp_error($term)) {
                    return ['found' => true, 'id' => (int)$term->term_id, 'type' => 'term', 'taxonomy' => $tax];
                }
            }
        }

        return ['found' => false, 'id' => 0, 'type' => 'unknown', 'taxonomy' => ''];
    }

    private function render_log_row($row_num, $url, $status, $message) {
        $safe_url = $url ? esc_url($url) : '';
        $url_html = $safe_url
            ? '<a href="' . $safe_url . '" target="_blank" rel="noopener noreferrer">' . esc_html($url) . '</a>'
            : '<span style="color:#999;">(empty)</span>';

        $status_color = 'red';
        if ($status === 'OK') $status_color = 'green';
        if ($status === 'SKIP') $status_color = '#d78a00';

        return '<tr>
            <td>' . intval($row_num) . '</td>
            <td>' . $url_html . '</td>
            <td><strong style="color:' . esc_html($status_color) . ';">' . esc_html($status) . '</strong></td>
            <td>' . esc_html($message) . '</td>
        </tr>';
    }

    /**
     * CSV helpers
     */
    private function detect_csv_delimiter($file_handle) {
        $pos = ftell($file_handle);
        $sample = '';

        for ($i = 0; $i < 5; $i++) {
            $line = fgets($file_handle);
            if ($line !== false && trim($line) !== '') { $sample = $line; break; }
        }
        fseek($file_handle, $pos);

        if ($sample === '') return ',';

        $delims = [
            ','   => substr_count($sample, ','),
            ';'   => substr_count($sample, ';'),
            "\t"  => substr_count($sample, "\t")
        ];
        arsort($delims);
        $best = array_key_first($delims);

        return ($delims[$best] > 0) ? $best : ',';
    }

    private function delimiter_label($delimiter) {
        if ($delimiter === "\t") return 'TAB';
        if ($delimiter === ';') return '; (semicolon)';
        return ', (comma)';
    }

    private function fgetcsv_safe($handle, $delimiter) {
        $row = fgetcsv($handle, 0, $delimiter);
        if ($row === false) return false;

        if (is_array($row)) {
            foreach ($row as $k => $v) {
                if (is_string($v)) $row[$k] = trim($v);
            }
        }
        return $row;
    }

    private function strip_bom($text) {
        if (!is_string($text) || $text === '') return $text;
        return preg_replace('/^\xEF\xBB\xBF/', '', $text);
    }

    private function row_has_content($row) {
        if (!is_array($row)) return false;
        foreach ($row as $cell) {
            if (trim((string)$cell) !== '') return true;
        }
        return false;
    }

    private function normalize_url($url) {
        $url = trim((string)$url);
        if ($url === '') return '';

        if (preg_match('#^https?://#i', $url)) return $url;

        $site = home_url('/');
        $url = ltrim($url, '/');
        return rtrim($site, '/') . '/' . $url;
    }

    private function get_query_int($url, $key) {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!$query) return 0;
        parse_str($query, $params);
        if (!isset($params[$key])) return 0;
        return intval($params[$key]);
    }

    private function remove_query_arg_from_url($url, $key) {
        $parts = wp_parse_url($url);
        if (!$parts) return $url;

        $query = isset($parts['query']) ? $parts['query'] : '';
        if ($query) {
            parse_str($query, $params);
            if (isset($params[$key])) {
                unset($params[$key]);
                $parts['query'] = http_build_query($params);
            }
        }

        $scheme   = isset($parts['scheme']) ? $parts['scheme'] . '://' : '';
        $host     = isset($parts['host']) ? $parts['host'] : '';
        $port     = isset($parts['port']) ? ':' . $parts['port'] : '';
        $user     = isset($parts['user']) ? $parts['user'] : '';
        $pass     = isset($parts['pass']) ? ':' . $parts['pass']  : '';
        $pass     = ($user || $pass) ? "$pass@" : '';
        $path     = isset($parts['path']) ? $parts['path'] : '';
        $newquery = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
        $frag     = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

        return "{$scheme}{$user}{$pass}{$host}{$port}{$path}{$newquery}{$frag}";
    }
}


new OOm_SEO_Importer();
