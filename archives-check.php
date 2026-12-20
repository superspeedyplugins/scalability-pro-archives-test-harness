<?php
/**
 * Scalability Pro Archives test harness.
 *
 * Compares the shop and category listings Scalability Pro's Archives feature serves with the listings WordPress and
 * WooCommerce return for the same request with Archives switched off. Read-only by default. An opt-in write mode,
 * for staging sites only, changes one product's status, applies the Archives queue, checks every listing and
 * restores the product.
 *
 * Usage (from the WordPress root, or with --path):
 *
 *     wp --require=archives-check.php archives-check compare
 *     wp --require=archives-check.php archives-check compare --meta-sort=_stock_status
 *     wp --require=archives-check.php archives-check status-test --write --confirm-staging
 *     wp --require=archives-check.php archives-check undo <journal-file>
 *
 * Copyright (C) 2026 Super Speedy Plugins.
 *
 * This program is free software: you can redistribute it and/or modify it under the terms of the GNU General Public
 * License as published by the Free Software Foundation, version 3 of the License.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
 * warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along with this program. If not, see
 * <https://www.gnu.org/licenses/>.
 *
 * @license GPL-3.0-only
 */

if (!defined('WP_CLI') || !WP_CLI) {
    return;
}

if (!class_exists('SPRO_Archives_Check_Command')) {

    /**
     * Check that Scalability Pro's Archives listings match what WordPress itself returns.
     *
     * ## EXAMPLES
     *
     *     # Read-only comparison of the shop and up to 10 categories.
     *     wp --require=archives-check.php archives-check compare
     *
     *     # The same, including a stock-first custom field sort.
     *     wp --require=archives-check.php archives-check compare --meta-sort=_stock_status
     *
     *     # A multisite subsite.
     *     wp --require=archives-check.php --url=https://staging.example.com/shop2/ archives-check compare
     *
     *     # Staging only: change a product's status, apply the queue, check, restore.
     *     wp --require=archives-check.php archives-check status-test --write --confirm-staging
     */
    class SPRO_Archives_Check_Command {

        const VERSION     = '1.0.0';
        const MIN_SPRO    = '6.58.1';
        const TOOL        = 'scalability-pro-archives-test-harness';

        /** Orderings WooCommerce offers in its sorting dropdown, plus title. Keys are ?orderby= values. */
        const ORDERINGS = array('menu_order', 'popularity', 'rating', 'date', 'price', 'price-desc', 'title');

        /**
         * @var string 'wp' (Archives switched off) or 'archives' (Archives serving WP-CLI) while a listing runs;
         *             'none' (settings untouched) otherwise, so wp ssa commands the harness runs see the real settings.
         */
        private $mode = 'none';

        /** @var bool Treat Archives as enabled for this run only (in memory) although its setting is off. */
        private $assume_enabled = false;

        /** @var array Per-run capture: Archives queries, database errors, PHP warnings. */
        private $capture = array();

        /** @var bool Whether the capture hooks are installed. */
        private $hooked = false;

        /** @var array The active custom field sort snippet for the main query, or null. */
        private $meta_sort = null;

        // ------------------------------------------------------------------------------------------------------
        // Commands
        // ------------------------------------------------------------------------------------------------------

        /**
         * Compare Archives listings with WordPress's own, read-only.
         *
         * Discovers the shop and the product categories, runs each listing twice in this process (once with
         * Archives switched off in memory, once with Archives serving) for every ordering and the first pages,
         * and reports any difference in product IDs, their order, found_posts or max_num_pages. Nothing is
         * written to the database by the harness.
         *
         * ## OPTIONS
         *
         * [--max-categories=<n>]
         * : How many product categories to check, largest first. 0 checks none, `all` checks every one.
         * ---
         * default: 10
         * ---
         *
         * [--categories=<slugs>]
         * : Check these product category slugs (comma separated) instead of discovering them.
         *
         * [--no-shop]
         * : Do not check the shop page.
         *
         * [--orderings=<list>]
         * : Comma-separated ?orderby= values to check. `default` is the store's default sorting with no
         * ?orderby= parameter, as a first visit sees it.
         * ---
         * default: default,menu_order,popularity,rating,date,price,price-desc,title
         * ---
         *
         * [--meta-sort=<specs>]
         * : Custom field sorts to add, comma separated, each `<meta_key>[:ASC|DESC][:num]`, for example
         * `_stock_status` for a stock-first sort. Each is checked in the two forms stores use: a named
         * meta_query clause (form A) and meta_key with an orderby array (form B), both followed by date
         * DESC and ID DESC, applied to the main query the way a pre_get_posts snippet does.
         *
         * [--pages=<n>]
         * : Check pages 1 to n of every listing, plus its last page.
         * ---
         * default: 3
         * ---
         *
         * [--per-page=<n>]
         * : Products per page. Default: what the store uses (WooCommerce's loop_shop_per_page).
         *
         * [--variants=<list>]
         * : `main` is the shop or category page's own query. `ids` is the same listing as a secondary
         * WP_Query asking for IDs only, the shape product blocks, shortcodes and theme grids use.
         * ---
         * default: main,ids
         * ---
         *
         * [--strict-ties]
         * : Count a different order among products WordPress itself leaves unordered (equal title and
         * menu order) as a mismatch.
         *
         * [--assume-enabled]
         * : Archives is built but switched off in its settings: switch it on for this run only, in memory.
         *
         * [--ignore-version]
         * : Run on a Scalability Pro version older than the one this harness was written for.
         *
         * [--report=<file>]
         * : Where to write the JSON report. Default: archives-check-report-<blog>-<time>.json in the current
         * directory.
         *
         * [--verbose]
         * : Print every listing, not only mismatches.
         *
         * ## EXAMPLES
         *
         *     wp --require=archives-check.php archives-check compare
         *     wp --require=archives-check.php archives-check compare --meta-sort=_stock_status --pages=5
         *     wp --require=archives-check.php archives-check compare --categories=shoes,hats --orderings=default,price
         *
         * @when after_wp_load
         */
        public function compare($args, $assoc_args) {
            $env  = $this->preflight($assoc_args);
            $opts = $this->options($assoc_args);
            $this->print_environment($env);

            $listings = $this->discover_listings($opts);
            WP_CLI::log(sprintf('Listings: %s%d categor%s, %d ordering%s, %s, pages 1-%d plus the last page.',
                $opts['shop'] ? 'the shop and ' : '', count($listings['categories']), count($listings['categories']) === 1 ? 'y' : 'ies',
                count($listings['orderings']), count($listings['orderings']) === 1 ? '' : 's', implode(' and ', $opts['variants']) . ' quer' . (count($opts['variants']) === 1 ? 'y' : 'ies'), $opts['pages']));
            WP_CLI::log('');

            $results = $this->compare_listings($listings, $opts, null);
            $summary = $this->summarise($results);
            $this->print_results($results, $opts['verbose']);

            $report = array(
                'tool'        => self::TOOL,
                'version'     => self::VERSION,
                'command'     => 'compare',
                'generated'   => gmdate('c'),
                'environment' => $env,
                'options'     => $opts,
                'summary'     => $summary,
                'listings'    => $results,
            );
            $file = $this->write_report($report, isset($assoc_args['report']) ? $assoc_args['report'] : '');
            $this->finish($summary, $file);
        }

        /**
         * STAGING ONLY. Change a product's status, apply the Archives queue, check every listing, restore it.
         *
         * For each of private, draft and trash in turn: records the product in a journal file, changes its
         * status as an editor would, checks the listings before the queue is applied (the product must already
         * be gone), runs `wp ssa drain`, compares the product's listings with WordPress's (the product must be
         * absent from every one), then restores the product exactly as the journal recorded it, drains again
         * and checks the listings once more. The restore is part of each test case: a case that cannot restore
         * the product fails. `wp archives-check undo <journal>` restores anything a crashed run left behind.
         *
         * ## OPTIONS
         *
         * [--write]
         * : Required. This command changes products.
         *
         * [--confirm-staging]
         * : Required. Confirms this is a staging copy, not the live store.
         *
         * [--product=<id>]
         * : The product to change. Default: the first product on the first page of the shop.
         *
         * [--statuses=<list>]
         * : Comma-separated statuses to test.
         * ---
         * default: private,draft,trash
         * ---
         *
         * [--journal=<file>]
         * : Where to record the changes. Default: archives-check-journal-<blog>-<time>.json in the current
         * directory.
         *
         * [--orderings=<list>]
         * : As for compare.
         * ---
         * default: default,menu_order,popularity,rating,date,price,price-desc,title
         * ---
         *
         * [--meta-sort=<specs>]
         * : As for compare.
         *
         * [--pages=<n>]
         * : As for compare.
         * ---
         * default: 3
         * ---
         *
         * [--per-page=<n>]
         * : As for compare.
         *
         * [--variants=<list>]
         * : As for compare.
         * ---
         * default: main,ids
         * ---
         *
         * [--strict-ties]
         * : As for compare.
         *
         * [--assume-enabled]
         * : As for compare.
         *
         * [--ignore-version]
         * : As for compare.
         *
         * [--report=<file>]
         * : Where to write the JSON report.
         *
         * [--verbose]
         * : Print every listing, not only mismatches.
         *
         * ## EXAMPLES
         *
         *     wp --require=archives-check.php archives-check status-test --write --confirm-staging
         *     wp --require=archives-check.php archives-check status-test --write --confirm-staging --product=123 --statuses=private
         *
         * @subcommand status-test
         * @when after_wp_load
         */
        public function status_test($args, $assoc_args) {
            if (empty($assoc_args['write']) || empty($assoc_args['confirm-staging'])) {
                WP_CLI::error('status-test changes products. Run it on a staging copy only, with both --write and --confirm-staging.', false);
                exit(3);
            }
            $env  = $this->preflight($assoc_args);
            $opts = $this->options($assoc_args);
            $this->print_environment($env);

            $statuses = array_values(array_filter(array_map('trim', explode(',', isset($assoc_args['statuses']) ? $assoc_args['statuses'] : 'private,draft,trash'))));
            foreach ($statuses as $st) {
                if (!in_array($st, array('private', 'draft', 'trash', 'pending'), true)) {
                    WP_CLI::error("Unknown status '{$st}': use private, draft, pending or trash.", false);
                    exit(3);
                }
            }
            if (!function_exists('sstr_tf_init_table_maintenance') || !class_exists('SSTR_Table_Maintenance')) {
                WP_CLI::error('The Archives queue is not available on this site, so the status test cannot run.', false);
                exit(3);
            }

            $product = isset($assoc_args['product']) ? (int) $assoc_args['product'] : $this->pick_product($opts);
            $post    = $product ? get_post($product) : null;
            if (!$post || $post->post_type !== 'product' || $post->post_status !== 'publish') {
                WP_CLI::error('No published product to test' . ($product ? " (product {$product} is not a published product)" : '') . '.', false);
                exit(3);
            }

            $journal = isset($assoc_args['journal']) && $assoc_args['journal'] !== '' ? $assoc_args['journal']
                : getcwd() . '/archives-check-journal-' . get_current_blog_id() . '-' . gmdate('Ymd-His') . '.json';
            $plan    = preg_replace('/\.json$/', '', $journal) . '.plan.json';
            file_put_contents($plan, wp_json_encode(array('options' => $opts, 'assume_enabled' => $this->assume_enabled), JSON_PRETTY_PRINT));
            $this->journal_init($journal, $product);

            WP_CLI::log(sprintf('Product: %d "%s". Journal: %s', $product, get_the_title($product), $journal));
            WP_CLI::log('The product is restored at the end of every case. If this run is interrupted, restore it with:');
            WP_CLI::log("  wp archives-check undo " . $journal);
            WP_CLI::log('');

            $cases = array();
            foreach ($statuses as $status) {
                WP_CLI::log("== publish -> {$status}");
                $case = array('status' => $status, 'product' => $product, 'steps' => array(), 'failures' => array());

                $step = $this->child('change', $product, $status, $journal, $plan);
                $case['steps']['change'] = $step;
                $this->absorb($case, $step, 'before the queue is applied');

                if (empty($step['changed'])) {
                    $case['failures'][] = 'the status change did not happen: ' . (isset($step['error']) ? $step['error'] : 'see the report');
                } else {
                    $waiting = $this->queue_waiting($product);
                    $drain   = WP_CLI::runcommand('ssa drain', array('launch' => true, 'exit_error' => false, 'return' => 'all'));
                    $case['steps']['drain'] = array('waiting_before' => $waiting, 'exit' => $drain->return_code, 'output' => trim($drain->stdout . "\n" . $drain->stderr));
                    WP_CLI::log("  wp ssa drain: " . trim($drain->stdout) . ($waiting !== null ? " (queue entry for the product before: {$waiting})" : ''));
                    if ($drain->return_code !== 0) {
                        $case['failures'][] = 'wp ssa drain failed: ' . trim($drain->stderr);
                    }
                    $step = $this->child('check', $product, $status, $journal, $plan);
                    $case['steps']['after_drain'] = $step;
                    $this->absorb($case, $step, 'after wp ssa drain');
                }

                // The restore is part of the case and runs whatever happened above.
                $step = $this->child('restore', $product, $status, $journal, $plan);
                $case['steps']['restore'] = $step;
                $this->absorb($case, $step, 'restore');
                $drain = WP_CLI::runcommand('ssa drain', array('launch' => true, 'exit_error' => false, 'return' => 'all'));
                $case['steps']['drain_after_restore'] = array('exit' => $drain->return_code, 'output' => trim($drain->stdout . "\n" . $drain->stderr));
                $step = $this->child('verify-restored', $product, $status, $journal, $plan);
                $case['steps']['after_restore'] = $step;
                $this->absorb($case, $step, 'after the restore');

                $case['pass'] = !$case['failures'];
                WP_CLI::log($case['pass'] ? "  PASS publish -> {$status}" : "  FAIL publish -> {$status}");
                foreach ($case['failures'] as $f) {
                    WP_CLI::log("    - {$f}");
                }
                WP_CLI::log('');
                $cases[] = $case;
            }

            $failed  = count(array_filter($cases, function ($c) { return !$c['pass']; }));
            $summary = array('cases' => count($cases), 'passed' => count($cases) - $failed, 'failed' => $failed,
                'mismatches' => $failed, 'served' => 1, 'journal' => $journal);
            $file    = $this->write_report(array(
                'tool'        => self::TOOL,
                'version'     => self::VERSION,
                'command'     => 'status-test',
                'generated'   => gmdate('c'),
                'environment' => $env,
                'options'     => $opts,
                'product'     => $product,
                'summary'     => $summary,
                'cases'       => $cases,
            ), isset($assoc_args['report']) ? $assoc_args['report'] : '');
            @unlink($plan);
            WP_CLI::log(sprintf('Status test: %d case%s, %d passed, %d failed.', count($cases), count($cases) === 1 ? '' : 's', count($cases) - $failed, $failed));
            WP_CLI::log("Journal: {$journal}");
            WP_CLI::log("Report: {$file}");
            if ($failed) {
                WP_CLI::log('Result: FAIL');
                exit(1);
            }
            WP_CLI::log('Result: PASS');
        }

        /**
         * Restore every product a status-test journal records as changed and not yet restored.
         *
         * ## OPTIONS
         *
         * <journal>
         * : The journal file status-test wrote.
         *
         * @when after_wp_load
         */
        public function undo($args, $assoc_args) {
            $journal = $args[0];
            $data    = $this->journal_read($journal);
            $pending = 0;
            foreach ($data['changes'] as $i => $change) {
                if (!empty($change['restored_at'])) {
                    continue;
                }
                $pending++;
                $r = $this->restore_change($journal, $i);
                WP_CLI::log(sprintf('Product %d (%s): %s', $change['product_id'], $change['test_status'], $r['ok'] ? 'restored' : 'NOT fully restored: ' . implode('; ', $r['problems'])));
            }
            if (!$pending) {
                WP_CLI::success('Nothing to restore: every change in the journal was restored.');
                return;
            }
            WP_CLI::log("Run 'wp ssa drain' to apply the restore to the Archives table now, or let the queue processor do it.");
        }

        /**
         * Internal: one step of status-test, run in its own process. Not for direct use.
         *
         * ## OPTIONS
         *
         * --action=<action>
         * : change, check, restore or verify-restored.
         *
         * --product=<id>
         * : Product ID.
         *
         * --status=<status>
         * : The status under test.
         *
         * --journal=<file>
         * : Journal file.
         *
         * --plan=<file>
         * : The options file status-test wrote.
         *
         * @subcommand _step
         * @when after_wp_load
         */
        public function step($args, $assoc_args) {
            $plan = json_decode((string) file_get_contents($assoc_args['plan']), true);
            $opts = $plan['options'];
            $this->assume_enabled = !empty($plan['assume_enabled']);
            $this->current_opts   = $opts;
            $this->hook();
            $product = (int) $assoc_args['product'];
            $status  = $assoc_args['status'];
            $journal = $assoc_args['journal'];
            $out     = array('action' => $assoc_args['action'], 'failures' => array());

            // Writes made by this harness must not pass post content through KSES: without a user that has
            // unfiltered_html, wp_update_post() would strip markup from the product description.
            kses_remove_filters();

            switch ($assoc_args['action']) {
                case 'change':
                    $before = $this->compare_listings($this->product_listings($product, $opts), $opts, $product);
                    $out['listed_before'] = $this->listings_containing($before, $product);
                    $out['mismatches_before'] = $this->summarise($before)['mismatches'];
                    if ($out['mismatches_before']) {
                        $out['failures'][] = $out['mismatches_before'] . ' of the product\'s listings did not match WordPress before the change (run compare first)';
                    }
                    if (!$out['listed_before']) {
                        $out['failures'][] = 'the product is in none of its listings before the change, so the case proves nothing';
                    }
                    $this->journal_add($journal, $product, $status);
                    // Leave the change in the Archives queue for `wp ssa drain` instead of applying it at the end
                    // of this process, so the queue path is what the next step tests.
                    add_filter('sstr_archives_request_drain_budget', function () { return 0.0; }, PHP_INT_MAX);
                    if ($status === 'trash') {
                        $ok = (bool) wp_trash_post($product);
                    } else {
                        $r  = wp_update_post(array('ID' => $product, 'post_status' => $status), true);
                        $ok = !is_wp_error($r) && $r;
                    }
                    clean_post_cache($product);
                    $out['changed'] = $ok && get_post_status($product) === $status;
                    if (!$out['changed']) {
                        $out['error'] = 'the product status is ' . get_post_status($product) . ', expected ' . $status;
                        break;
                    }
                    $this->journal_mark($journal, $product, $status, 'changed_at');
                    // Before the queue is applied the Archives row still says publish. The product must not be
                    // shown anyway, and each total must be WordPress's.
                    $out['indexed_status'] = $this->indexed_status($product);
                    // Only the page that held the product is corrected before the queue is applied: there the product
                    // must be gone and the total must be WordPress's. Other pages of the listing may be one product out
                    // (the table is behind) until the queue applies the change; that is recorded, not failed.
                    $window = $this->compare_listings($before, $opts, $product, true);
                    $out['window'] = $this->summarise($window);
                    $out['window']['held_product'] = 0;
                    $out['window']['behind_elsewhere'] = 0;
                    $out['listings'] = $window;
                    foreach ($window as $i => $r) {
                        if (!empty($r['product_shown'])) {
                            $out['failures'][] = 'product still shown: ' . $r['label'];
                        }
                        $held = in_array((int) $product, $before[$i]['archives']['ids'], true);
                        if (!$held) {
                            if ($r['status'] === 'mismatch') {
                                $out['window']['behind_elsewhere']++;
                            }
                            continue;
                        }
                        $out['window']['held_product']++;
                        $past_end = !$r['archives']['ids'] && !$r['wordpress']['ids'];
                        if (!$past_end && ($r['archives']['found_posts'] !== $r['wordpress']['found_posts'] || $r['archives']['max_num_pages'] !== $r['wordpress']['max_num_pages'])) {
                            $out['failures'][] = sprintf('%s: total with Archives %d, WordPress %d', $r['label'], $r['archives']['found_posts'], $r['wordpress']['found_posts']);
                        }
                        if (!$this->only_page_holes($r) && $r['status'] === 'mismatch') {
                            $out['failures'][] = $r['label'] . ': ' . implode('; ', $r['reasons']);
                        }
                    }
                    break;

                case 'check':
                    $listings = $this->product_listings($product, $opts);
                    $res = $this->compare_listings($listings, $opts, $product);
                    $out['indexed_status'] = $this->indexed_status($product);
                    $out['summary'] = $this->summarise($res);
                    $out['listings'] = $res;
                    foreach ($res as $r) {
                        if (!empty($r['product_shown'])) {
                            $out['failures'][] = 'product still shown: ' . $r['label'];
                        }
                        if ($r['status'] === 'mismatch') {
                            $out['failures'][] = $r['label'] . ': ' . implode('; ', $r['reasons']);
                        }
                    }
                    if (!$out['summary']['served']) {
                        $out['failures'][] = 'Archives served none of the listings, so the case proves nothing';
                    }
                    break;

                case 'restore':
                    $data = $this->journal_read($journal);
                    $idx  = $this->journal_index($data, $product, $status);
                    if ($idx === null) {
                        $out['failures'][] = 'no journal entry to restore from';
                        break;
                    }
                    if (!empty($data['changes'][$idx]['restored_at'])) {
                        $out['restored'] = true;
                        break;
                    }
                    $r = $this->restore_change($journal, $idx);
                    $out['restored'] = $r['ok'];
                    $out['fixed_fields'] = $r['fixed'];
                    foreach ($r['problems'] as $p) {
                        $out['failures'][] = 'restore: ' . $p;
                    }
                    break;

                case 'verify-restored':
                    $data = $this->journal_read($journal);
                    $idx  = $this->journal_index($data, $product, $status);
                    $diff = $idx === null ? array('no journal entry') : $this->snapshot_diff($data['changes'][$idx]['snapshot'], $this->snapshot($product));
                    foreach ($diff as $d) {
                        $out['failures'][] = 'not restored exactly: ' . $d;
                    }
                    $listings = $this->product_listings($product, $opts);
                    $res = $this->compare_listings($listings, $opts, $product);
                    $out['indexed_status'] = $this->indexed_status($product);
                    $out['summary'] = $this->summarise($res);
                    $out['listings'] = $res;
                    $out['listed_after'] = $this->listings_containing($res, $product, 'archives');
                    foreach ($res as $r) {
                        if ($r['status'] === 'mismatch') {
                            $out['failures'][] = $r['label'] . ': ' . implode('; ', $r['reasons']);
                        }
                    }
                    if (!$out['listed_after']) {
                        $out['failures'][] = 'the restored product is in none of its Archives listings';
                    }
                    break;
            }
            echo "\n" . wp_json_encode($out) . "\n";
        }

        // ------------------------------------------------------------------------------------------------------
        // Environment
        // ------------------------------------------------------------------------------------------------------

        /** Detect versions and Archives state; stop with exit code 2 or 3 when nothing can be compared. */
        private function preflight($assoc_args) {
            global $wpdb;
            $this->assume_enabled = !empty($assoc_args['assume-enabled']);
            $env = array(
                'site'            => home_url('/'),
                'blog_id'         => get_current_blog_id(),
                'multisite'       => is_multisite(),
                'wordpress'       => get_bloginfo('version'),
                'woocommerce'     => defined('WC_VERSION') ? WC_VERSION : null,
                'scalability_pro' => defined('SPRO_VERSION') ? SPRO_VERSION : null,
                'php'             => PHP_VERSION,
                'mysql'           => $wpdb->db_server_info(),
                'harness'         => self::VERSION,
            );
            if (!class_exists('WooCommerce') || !function_exists('WC')) {
                WP_CLI::error('WooCommerce is not active on this site' . (is_multisite() ? ' (for a subsite, pass its --url)' : '') . '.', false);
                exit(3);
            }
            if (!$env['scalability_pro']) {
                WP_CLI::error('Scalability Pro is not active on this site (SPRO_VERSION is not defined)' . (is_multisite() ? '; for a subsite, pass its --url' : '') . '.', false);
                exit(3);
            }
            if (version_compare($env['scalability_pro'], self::MIN_SPRO, '<') && empty($assoc_args['ignore-version'])) {
                WP_CLI::error(sprintf('Scalability Pro %s is older than %s, the version this harness was written for. Update it, or pass --ignore-version to run anyway.', $env['scalability_pro'], self::MIN_SPRO), false);
                exit(3);
            }
            $loaded   = function_exists('sstr_will_serve') && function_exists('sstr_archives_serves');
            $settings = get_option('sstr_settings');
            $table    = $wpdb->prefix . 'sstr_object_ancestors';
            $exists   = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
            $env['archives'] = array(
                'loaded'              => $loaded,
                'disabled_by_constant'=> defined('SPRO_DISABLE_ARCHIVES') && SPRO_DISABLE_ARCHIVES,
                'enabled_setting'     => is_array($settings) && isset($settings['enabled']) && $settings['enabled'] === 'enabled',
                'assume_enabled'      => $this->assume_enabled,
                'table_exists'        => $exists,
                'table_rows'          => $exists ? (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`") : 0,
                'built_at'            => get_option('sstr_ancestors_updated') ?: null,
                'build_in_progress'   => (bool) get_option('sstr_ancestors_building'),
                'serve_contexts'      => is_array($settings) && isset($settings['serve']) ? $settings['serve'] : null,
                'fallback_when_behind'=> is_array($settings) && isset($settings['fallback_when_behind']) ? $settings['fallback_when_behind'] : 'disabled',
                'meta_ordering_keys'  => is_array($settings) && isset($settings['meta_ordering_keys']) ? array_keys((array) $settings['meta_ordering_keys']) : array(),
                'queue_waiting'       => null,
                'queue_lag_seconds'   => null,
                'bypass_reason'       => '',
            );
            $queue = $wpdb->prefix . 'sstr_archives_queue';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $queue)) === $queue) {
                $env['archives']['queue_waiting'] = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$queue}` WHERE applied_seq <> seq");
            }
            if ($loaded && function_exists('sstr_archives_queue_lag')) {
                $env['archives']['queue_lag_seconds'] = round((float) sstr_archives_queue_lag(), 1);
                $env['archives']['bypass_reason']     = function_exists('sstr_archives_bypass_reason') ? (string) sstr_archives_bypass_reason() : '';
            }
            if (!$loaded) {
                WP_CLI::error('Scalability Pro is active but its Archives feature is not loaded' . ($env['archives']['disabled_by_constant'] ? ' (SPRO_DISABLE_ARCHIVES is defined in wp-config.php)' : '') . '. Nothing to compare.', false);
                exit(2);
            }
            if (!$exists) {
                WP_CLI::error('The Archives table has not been built on this site. Build it (wp ssa build) and run this again.', false);
                exit(2);
            }
            if (!$env['archives']['enabled_setting'] && !$this->assume_enabled) {
                WP_CLI::error('Archives is switched off in its settings, so it serves no listings. Switch it on, or pass --assume-enabled to switch it on for this run only, in memory.', false);
                exit(2);
            }
            $this->hook();
            return $env;
        }

        private function print_environment($env) {
            $a = $env['archives'];
            WP_CLI::log(sprintf('Scalability Pro Archives test harness %s', self::VERSION));
            WP_CLI::log(sprintf('Site: %s (blog %d%s)', $env['site'], $env['blog_id'], $env['multisite'] ? ', multisite' : ''));
            WP_CLI::log(sprintf('WordPress %s, WooCommerce %s, Scalability Pro %s, PHP %s, database %s', $env['wordpress'], $env['woocommerce'], $env['scalability_pro'], $env['php'], $env['mysql']));
            WP_CLI::log(sprintf('Archives: %s, table built (%s rows), queue %s, fallback while behind %s',
                $a['enabled_setting'] ? 'switched on' : 'switched off in its settings, switched on in memory for this run',
                number_format($a['table_rows']),
                $a['queue_waiting'] === null ? 'not created' : $a['queue_waiting'] . ' waiting' . ($a['queue_lag_seconds'] ? ', oldest ' . $a['queue_lag_seconds'] . ' s' : ''),
                $a['fallback_when_behind']));
            if ($a['bypass_reason'] !== '') {
                WP_CLI::warning('Archives is not serving listings right now, because ' . $a['bypass_reason'] . '. Every listing will be WordPress\'s own; run wp ssa drain first.');
            }
            if ($a['build_in_progress']) {
                WP_CLI::warning('An Archives build is in progress. Results reflect the table as it is now.');
            }
        }

        /** Normalise the options both commands share. */
        private function options($a) {
            $orderings = array_values(array_filter(array_map('trim', explode(',', isset($a['orderings']) ? $a['orderings'] : 'default,' . implode(',', self::ORDERINGS)))));
            $metas = array();
            if (!empty($a['meta-sort'])) {
                foreach (explode(',', $a['meta-sort']) as $spec) {
                    $parts = array_map('trim', explode(':', trim($spec)));
                    if ($parts[0] === '') {
                        continue;
                    }
                    $m = array('key' => $parts[0], 'order' => 'ASC', 'numeric' => false);
                    foreach (array_slice($parts, 1) as $p) {
                        if (strtoupper($p) === 'DESC' || strtoupper($p) === 'ASC') {
                            $m['order'] = strtoupper($p);
                        } elseif (strtolower($p) === 'num') {
                            $m['numeric'] = true;
                        } else {
                            WP_CLI::error("Cannot read --meta-sort '{$spec}': use <meta_key>[:ASC|DESC][:num].", false);
                            exit(3);
                        }
                    }
                    $metas[] = $m;
                }
            }
            foreach ($metas as $m) {
                $orderings[] = 'meta:A:' . $m['key'] . ':' . $m['order'] . ($m['numeric'] ? ':num' : '');
                $orderings[] = 'meta:B:' . $m['key'] . ':' . $m['order'] . ($m['numeric'] ? ':num' : '');
            }
            $variants = array_values(array_intersect(array('main', 'ids'), array_map('trim', explode(',', isset($a['variants']) ? $a['variants'] : 'main,ids'))));
            $max = isset($a['max-categories']) ? $a['max-categories'] : 10;
            return array(
                'shop'           => empty($a['no-shop']),
                'max_categories' => $max === 'all' ? -1 : max(0, (int) $max),
                'categories'     => !empty($a['categories']) ? array_values(array_filter(array_map('trim', explode(',', $a['categories'])))) : array(),
                'orderings'      => array_values(array_unique($orderings)),
                'meta_sorts'     => $metas,
                'pages'          => max(1, (int) (isset($a['pages']) ? $a['pages'] : 3)),
                'per_page'       => !empty($a['per-page']) ? max(1, (int) $a['per-page']) : 0,
                'variants'       => $variants ?: array('main'),
                'strict_ties'    => !empty($a['strict-ties']),
                'verbose'        => !empty($a['verbose']),
            );
        }

        // ------------------------------------------------------------------------------------------------------
        // Listings
        // ------------------------------------------------------------------------------------------------------

        /** Shop + categories + orderings for compare. */
        private function discover_listings($opts) {
            $cats = array();
            if ($opts['categories']) {
                foreach ($opts['categories'] as $slug) {
                    $t = get_term_by('slug', $slug, 'product_cat');
                    if (!$t) {
                        WP_CLI::error("No product category with the slug '{$slug}'.", false);
                        exit(3);
                    }
                    $cats[] = $t;
                }
            } elseif ($opts['max_categories'] !== 0) {
                $q = array('taxonomy' => 'product_cat', 'hide_empty' => true, 'orderby' => 'count', 'order' => 'DESC');
                if ($opts['max_categories'] > 0) {
                    $q['number'] = $opts['max_categories'];
                }
                $cats = get_terms($q);
                if (is_wp_error($cats)) {
                    $cats = array();
                }
            }
            $default = (string) apply_filters('woocommerce_default_catalog_orderby', get_option('woocommerce_default_catalog_orderby', 'menu_order'));
            $orderings = array();
            foreach ($opts['orderings'] as $o) {
                // The store's default sorting is already the 'default' listing.
                if ($o !== 'default' && $o === $default && in_array('default', $opts['orderings'], true)) {
                    continue;
                }
                $orderings[] = $o;
            }
            foreach ($opts['meta_sorts'] as $m) {
                $configured = $this->configured_meta_keys();
                if (!in_array($m['key'], $configured, true)) {
                    WP_CLI::warning(sprintf("The custom field %s is not mirrored in the Archives table (configured: %s), so WordPress's own query answers those listings. Add it in Archives' settings to check Archives serving it.", $m['key'], $configured ? implode(', ', $configured) : 'none'));
                }
            }
            return array(
                'shop'       => $opts['shop'],
                'categories' => array_map(function ($t) { return array('term_id' => (int) $t->term_id, 'slug' => $t->slug, 'name' => $t->name, 'count' => (int) $t->count); }, $cats),
                'orderings'  => $orderings,
                'default'    => $default,
            );
        }

        /** The listings a product belongs to: the shop and each of its categories and their ancestors. */
        private function product_listings($product, $opts) {
            $ids = array();
            foreach (wp_get_post_terms($product, 'product_cat', array('fields' => 'ids')) as $tid) {
                $ids[$tid] = true;
                foreach (get_ancestors($tid, 'product_cat', 'taxonomy') as $a) {
                    $ids[$a] = true;
                }
            }
            $cats = array();
            foreach (array_keys($ids) as $tid) {
                $t = get_term($tid, 'product_cat');
                if ($t && !is_wp_error($t)) {
                    $cats[] = array('term_id' => (int) $t->term_id, 'slug' => $t->slug, 'name' => $t->name, 'count' => (int) $t->count);
                }
            }
            $o = $opts;
            $o['categories'] = array();
            $o['max_categories'] = 0;
            $l = $this->discover_listings($o);
            $l['shop'] = true;
            $l['categories'] = $cats;
            return $l;
        }

        private function configured_meta_keys() {
            $s = get_option('sstr_settings');
            return is_array($s) && isset($s['meta_ordering_keys']) ? array_map('strval', array_keys((array) $s['meta_ordering_keys'])) : array();
        }

        /**
         * Run every listing in both modes and compare. With $listings already results (an array of rows from an
         * earlier run), the same listing keys are re-run.
         *
         * @param array    $listings     discover_listings() output, or earlier results to repeat.
         * @param array    $opts
         * @param int|null $watch        A product whose presence to record.
         * @param bool     $repeat       $listings is an earlier result set.
         * @return array
         */
        private function compare_listings($listings, $opts, $watch, $repeat = false) {
            $results = array();
            if ($repeat || (isset($listings[0]) && isset($listings[0]['key']))) {
                foreach ($listings as $row) {
                    $results[] = $this->compare_one($row['spec'], $opts, $watch);
                }
                return $results;
            }
            $contexts = array();
            if ($listings['shop']) {
                $contexts[] = array('type' => 'shop');
            }
            foreach ($listings['categories'] as $c) {
                $contexts[] = array('type' => 'category') + $c;
            }
            $total = count($contexts) * count($listings['orderings']) * count($opts['variants']);
            $done  = 0;
            foreach ($contexts as $ctx) {
                foreach ($listings['orderings'] as $ordering) {
                    foreach ($opts['variants'] as $variant) {
                        $spec  = array('context' => $ctx, 'ordering' => $ordering, 'variant' => $variant, 'page' => 1, 'default' => $listings['default']);
                        $first = $this->compare_one($spec, $opts, $watch);
                        $results[] = $first;
                        $last  = max(1, (int) $first['wordpress']['max_num_pages']);
                        $pages = range(2, max(2, min($opts['pages'], $last)));
                        if ($opts['pages'] < 2 || $last < 2) {
                            $pages = array();
                        }
                        if ($last > $opts['pages']) {
                            $pages[] = $last;
                        }
                        foreach ($pages as $p) {
                            $spec['page'] = $p;
                            $results[] = $this->compare_one($spec, $opts, $watch);
                        }
                        $done++;
                        if (!$watch && $total > 20 && $done % 20 === 0) {
                            WP_CLI::log(sprintf('  ... %d of %d listing groups', $done, $total));
                        }
                    }
                }
            }
            return $results;
        }

        /** One listing, WordPress first, then Archives. */
        private function compare_one($spec, $opts, $watch) {
            $wp  = $this->run_listing($spec, $opts, 'wp');
            $arc = $this->run_listing($spec, $opts, 'archives');
            $row = array(
                'key'       => $this->listing_key($spec),
                'label'     => $this->listing_label($spec),
                'url'       => $this->listing_url($spec),
                'spec'      => $spec,
                'served'    => $arc['served'],
                'status'    => 'match',
                'reasons'   => array(),
                'notes'     => array(),
                'wordpress' => $wp,
                'archives'  => $arc,
            );
            $r = &$row['reasons'];
            if ($wp['db_errors']) {
                $row['notes'][] = 'WordPress\'s own query reported a database error: ' . implode(' | ', $wp['db_errors']);
            }
            if ($arc['db_errors'] && $arc['db_errors'] !== $wp['db_errors']) {
                $r[] = 'database error with Archives: ' . implode(' | ', $arc['db_errors']);
            }
            if ($arc['php_warnings']) {
                $r[] = 'PHP warnings from Scalability Pro: ' . implode(' | ', array_unique($arc['php_warnings']));
            }
            // Past the last page WordPress returns no products and leaves found_posts at 0 (it never counts them), so
            // when both pages are empty there is no total of WordPress's to compare.
            $past_end = $spec['page'] > 1 && !$wp['ids'] && !$arc['ids'];
            if ($past_end) {
                $row['notes'][] = 'both pages are empty (past the last page), so totals are not compared';
            } elseif ($arc['found_posts'] !== $wp['found_posts']) {
                $r[] = sprintf('found_posts: WordPress %d, Archives %d', $wp['found_posts'], $arc['found_posts']);
            }
            if (!$past_end && $arc['max_num_pages'] !== $wp['max_num_pages']) {
                $r[] = sprintf('max_num_pages: WordPress %d, Archives %d', $wp['max_num_pages'], $arc['max_num_pages']);
            }
            $dupes = array_keys(array_filter(array_count_values($arc['ids']), function ($n) { return $n > 1; }));
            if ($dupes) {
                $r[] = 'duplicate products on the page with Archives: ' . implode(', ', $dupes);
            }
            if ($arc['ids'] !== $wp['ids']) {
                $missing = array_values(array_diff($wp['ids'], $arc['ids']));
                $extra   = array_values(array_diff($arc['ids'], $wp['ids']));
                if (!$missing && !$extra && count($arc['ids']) === count($wp['ids'])) {
                    $pos = 0;
                    while ($pos < count($wp['ids']) && $wp['ids'][$pos] === $arc['ids'][$pos]) {
                        $pos++;
                    }
                    $msg = sprintf('order: first difference at position %d, WordPress %d, Archives %d', $pos + 1, $wp['ids'][$pos], $arc['ids'][$pos]);
                } else {
                    $msg = sprintf('products: WordPress has %d, Archives has %d%s%s', count($wp['ids']), count($arc['ids']),
                        $missing ? '; missing with Archives: ' . implode(', ', array_slice($missing, 0, 20)) : '',
                        $extra ? '; only with Archives: ' . implode(', ', array_slice($extra, 0, 20)) : '');
                }
                if (!$opts['strict_ties'] && $this->tie_only($spec, $wp['ids'], $arc['ids'])) {
                    $row['status'] = 'tie-order';
                    $row['notes'][] = $msg . ' (only among products with the same sort values, which WordPress itself leaves unordered)';
                } else {
                    $r[] = $msg;
                }
            }
            if ($r) {
                $row['status'] = 'mismatch';
            }
            if (!$wp['ids'] && $spec['page'] === 1) {
                $row['notes'][] = 'WordPress returns no products for this listing, so it proves nothing';
            }
            if ($watch) {
                $row['product_shown']   = in_array((int) $watch, $arc['ids'], true);
                $row['product_in_wp']   = in_array((int) $watch, $wp['ids'], true);
            }
            unset($r);
            return $row;
        }

        /**
         * Run one listing. 'main' rebuilds the request's main query as the front end does (WooCommerce's
         * product_query applies, with ?orderby= from $_GET); 'ids' is a secondary fields=ids WP_Query.
         */
        private function run_listing($spec, $opts, $mode) {
            global $wpdb;
            $this->mode    = $mode;
            $this->capture = array('archives_queries' => 0, 'db_errors' => array(), 'php_warnings' => array());
            $ordering      = $spec['ordering'];
            $is_meta       = strpos($ordering, 'meta:') === 0;
            $saved_get     = $_GET;
            $_GET          = array();
            if ($ordering !== 'default' && !$is_meta) {
                $_GET['orderby'] = $ordering;
            }
            $this->meta_sort = $is_meta ? $this->parse_meta_ordering($ordering) : null;
            wp_set_current_user(0);
            $wpdb->last_error = '';
            if (class_exists('WC_Query')) {
                WC_Query::reset_chosen_attributes();
            }

            $prev = set_error_handler(array($this, 'on_php_error'));
            if ($spec['variant'] === 'main') {
                $vars = $spec['context']['type'] === 'shop' ? array('post_type' => 'product') : array('product_cat' => $spec['context']['slug']);
                if ($spec['page'] > 1) {
                    $vars['paged'] = $spec['page'];
                }
                if ($opts['per_page']) {
                    $vars['posts_per_page'] = $opts['per_page'];
                }
                $GLOBALS['wp_the_query'] = new WP_Query();
                $GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];
                $q = $GLOBALS['wp_query'];
                $q->query($vars);
            } else {
                $q = new WP_Query($this->ids_args($spec, $opts));
            }
            restore_error_handler();
            if ($wpdb->last_error !== '') {
                $this->capture['db_errors'][] = $wpdb->last_error;
            }
            WC()->query->remove_ordering_args();
            $this->meta_sort = null;
            $_GET = $saved_get;

            $ids = array();
            foreach ((array) $q->posts as $p) {
                $ids[] = is_object($p) ? (int) $p->ID : (int) $p;
            }
            $out = array(
                'ids'           => $ids,
                'found_posts'   => (int) $q->found_posts,
                'max_num_pages' => (int) $q->max_num_pages,
                'served'        => $this->capture['archives_queries'] > 0,
                'db_errors'     => array_values(array_unique($this->capture['db_errors'])),
                'php_warnings'  => $this->capture['php_warnings'],
            );
            $this->mode = 'none';
            return $out;
        }

        /** The fields=ids secondary query for a listing, built from WooCommerce's own catalogue rules. */
        private function ids_args($spec, $opts) {
            $wcq      = WC()->query;
            $tax      = array();
            if ($spec['context']['type'] === 'category') {
                $tax[] = array('taxonomy' => 'product_cat', 'field' => 'slug', 'terms' => $spec['context']['slug']);
            }
            $per_page = $opts['per_page'] ? $opts['per_page'] : (int) apply_filters('loop_shop_per_page', wc_get_default_products_per_row() * wc_get_default_product_rows_per_page());
            $args = array(
                'post_type'      => 'product',
                'post_status'    => 'publish',
                'fields'         => 'ids',
                'posts_per_page' => $per_page,
                'paged'          => $spec['page'],
                'tax_query'      => $wcq->get_tax_query($tax),
                'meta_query'     => $wcq->get_meta_query(),
            );
            if ($this->meta_sort) {
                $this->apply_meta_sort_args($args, $this->meta_sort);
            } else {
                $o = $spec['ordering'] === 'default' ? $spec['default'] : $spec['ordering'];
                $parts = explode('-', $o);
                $ordering = $wcq->get_catalog_ordering_args($parts[0], isset($parts[1]) ? $parts[1] : '');
                $args['orderby'] = $ordering['orderby'];
                $args['order']   = $ordering['order'];
                if (!empty($ordering['meta_key'])) {
                    $args['meta_key'] = $ordering['meta_key'];
                }
            }
            return $args;
        }

        private function parse_meta_ordering($ordering) {
            $p = explode(':', $ordering);
            return array('form' => $p[1], 'key' => $p[2], 'order' => $p[3], 'numeric' => isset($p[4]) && $p[4] === 'num');
        }

        /** A store's custom field sort, in form A (named clause) or B (meta_key + orderby array). */
        private function apply_meta_sort_args(&$args, $m) {
            if ($m['form'] === 'A') {
                $clause = array('key' => $m['key']);
                if ($m['numeric']) {
                    $clause['type'] = 'NUMERIC';
                }
                $existing = isset($args['meta_query']) ? $args['meta_query'] : array();
                $meta = array('relation' => 'AND', 'harness_sort_clause' => $clause);
                if (is_array($existing) && $existing) {
                    $meta[] = $existing;
                }
                $args['meta_query'] = $meta;
                $args['orderby'] = array('harness_sort_clause' => $m['order'], 'date' => 'DESC', 'ID' => 'DESC');
            } else {
                $args['meta_key'] = $m['key'];
                $args['orderby'] = array(($m['numeric'] ? 'meta_value_num' : 'meta_value') => $m['order'], 'date' => 'DESC', 'ID' => 'DESC');
            }
            unset($args['order']);
        }

        /** pre_get_posts after WooCommerce: the custom field sort snippet on the main query. */
        public function on_pre_get_posts($q) {
            if (!$this->meta_sort || !$q->is_main_query()) {
                return;
            }
            $args = array('meta_query' => $q->get('meta_query'));
            $this->apply_meta_sort_args($args, $this->meta_sort);
            foreach ($args as $k => $v) {
                $q->set($k, $v);
            }
        }

        /**
         * Whether two orderings differ only among products WordPress itself leaves unordered: the same sort
         * values at every position. Only the sorts whose SQL has no unique tie-breaker can tie: menu_order
         * (menu_order, title) and title.
         */
        private function tie_only($spec, $a, $b) {
            if (count($a) !== count($b)) {
                return false;
            }
            $o = $spec['ordering'] === 'default' ? $spec['default'] : $spec['ordering'];
            if (!in_array($o, array('menu_order', 'title'), true)) {
                return false;
            }
            $keys = function ($ids) use ($o) {
                $out = array();
                foreach ($ids as $id) {
                    $p = get_post($id);
                    $out[] = $o === 'title' ? $p->post_title : $p->menu_order . "\0" . $p->post_title;
                }
                return $out;
            };
            return $keys($a) === $keys($b);
        }

        private function only_page_holes($r) {
            // Before the queue is applied, Archives removes the changed product from the page it read (a page
            // one product short); the total must still be WordPress's.
            foreach ($r['reasons'] as $reason) {
                if (strpos($reason, 'products:') !== 0 && strpos($reason, 'order:') !== 0 && strpos($reason, 'found_posts:') !== 0 && strpos($reason, 'max_num_pages:') !== 0) {
                    return false;
                }
            }
            return !array_diff($r['archives']['ids'], $r['wordpress']['ids']);
        }

        private function listings_containing($results_or_listings, $product, $side = 'wordpress') {
            $rows = $results_or_listings;
            if (!isset($rows[0]['key'])) {
                $rows = $this->compare_listings($results_or_listings, $this->current_opts, $product);
            }
            $n = 0;
            foreach ($rows as $r) {
                if (in_array((int) $product, $r[$side]['ids'], true)) {
                    $n++;
                }
            }
            return $n;
        }

        // ------------------------------------------------------------------------------------------------------
        // Hooks
        // ------------------------------------------------------------------------------------------------------

        private function hook() {
            if ($this->hooked) {
                return;
            }
            $this->hooked = true;
            // Switch Archives off ('wp') or on for WP-CLI ('archives') for each query, in memory only. Archives
            // serves WP-CLI only when asked (its "Serve listings in" setting), so the switch is per query.
            add_filter('option_sstr_settings', array($this, 'filter_settings'), PHP_INT_MAX);
            add_filter('query', array($this, 'on_query'), PHP_INT_MAX);
            add_action('pre_get_posts', array($this, 'on_pre_get_posts'), 50);
        }

        public function filter_settings($v) {
            if ($this->mode === 'none') {
                return $v;
            }
            if (!is_array($v)) {
                $v = array();
            }
            if ($this->mode === 'wp') {
                $v['enabled'] = 'disabled';
            } else {
                if ($this->assume_enabled) {
                    $v['enabled'] = 'enabled';
                }
                if (!isset($v['serve']) || !is_array($v['serve'])) {
                    $v['serve'] = array();
                }
                $v['serve']['cli'] = 'enabled';
            }
            return $v;
        }

        public function on_query($sql) {
            global $wpdb;
            // Called before each query runs, so last_error belongs to the previous query.
            if ($wpdb->last_error !== '' && isset($this->capture['db_errors'])) {
                $this->capture['db_errors'][] = $wpdb->last_error;
            }
            if (isset($this->capture['archives_queries']) && false !== strpos($sql, $wpdb->prefix . 'sstr_object_ancestors')
                && preg_match('/^\s*\(?\s*SELECT/i', $sql)) {
                $this->capture['archives_queries']++;
            }
            return $sql;
        }

        public function on_php_error($no, $str, $file, $line) {
            if (in_array($no, array(E_WARNING, E_NOTICE, E_USER_WARNING, E_USER_NOTICE), true)
                && defined('SPROPLUGIN_DIR') && strpos(wp_normalize_path($file), wp_normalize_path(SPROPLUGIN_DIR)) === 0) {
                $this->capture['php_warnings'][] = sprintf('%s in %s:%d', $str, basename($file), $line);
            }
            return false;
        }

        // ------------------------------------------------------------------------------------------------------
        // Status test: journal, snapshot, restore
        // ------------------------------------------------------------------------------------------------------

        /** @var array Options of the current status-test step, for listings_containing(). */
        private $current_opts = array();

        private function pick_product($opts) {
            $spec = array('context' => array('type' => 'shop'), 'ordering' => 'default', 'variant' => 'main', 'page' => 1,
                'default' => (string) get_option('woocommerce_default_catalog_orderby', 'menu_order'));
            $r = $this->run_listing($spec, $opts, 'archives');
            foreach ($r['ids'] as $id) {
                if (wp_get_post_terms($id, 'product_cat', array('fields' => 'ids'))) {
                    return (int) $id;
                }
            }
            return 0;
        }

        /** Spawn one step in its own WP-CLI process; parse the JSON line it prints. */
        private function child($action, $product, $status, $journal, $plan) {
            $cmd = sprintf('archives-check _step --action=%s --product=%d --status=%s --journal=%s --plan=%s',
                $action, $product, $status, escapeshellarg($journal), escapeshellarg($plan));
            $r = WP_CLI::runcommand($cmd, array('launch' => true, 'exit_error' => false, 'return' => 'all'));
            $json = null;
            foreach (array_reverse(explode("\n", (string) $r->stdout)) as $line) {
                if (strpos(ltrim($line), '{') === 0) {
                    $json = json_decode($line, true);
                    break;
                }
            }
            if (!is_array($json)) {
                return array('action' => $action, 'failures' => array("the {$action} step did not complete (exit {$r->return_code}): " . trim(substr($r->stderr . ' ' . $r->stdout, -800))));
            }
            if ($r->return_code !== 0) {
                $json['failures'][] = "the {$action} step exited with {$r->return_code}: " . trim(substr($r->stderr, -400));
            }
            return $json;
        }

        private function absorb(&$case, $step, $phase) {
            foreach (isset($step['failures']) ? $step['failures'] : array() as $f) {
                $case['failures'][] = "{$phase}: {$f}";
            }
            $s = isset($step['summary']) ? $step['summary'] : (isset($step['window']) ? $step['window'] : null);
            if ($s) {
                $extra = isset($s['held_product']) ? sprintf(' (%d held the product; %d other pages one product out while the queue is behind, accepted)', $s['held_product'], $s['behind_elsewhere']) : '';
                WP_CLI::log(sprintf('  %s: %d listings, %d served by Archives, %d differ from WordPress%s%s', $phase, $s['listings'], $s['served'], $s['mismatches'], $extra,
                    isset($step['indexed_status']) && $step['indexed_status'] !== null ? ", Archives row status '{$step['indexed_status']}'" : ''));
            } elseif ($phase === 'restore') {
                WP_CLI::log('  restore: ' . (!empty($step['restored']) ? 'done' . (!empty($step['fixed_fields']) ? ' (put back directly: ' . implode(', ', $step['fixed_fields']) . ')' : '') : 'FAILED'));
            }
        }

        private function indexed_status($product) {
            global $wpdb;
            $v = $wpdb->get_var($wpdb->prepare("SELECT post_status FROM `{$wpdb->prefix}sstr_object_ancestors` WHERE ID = %d LIMIT 1", $product));
            return $v === null ? null : (string) $v;
        }

        private function queue_waiting($product) {
            global $wpdb;
            $t = $wpdb->prefix . 'sstr_archives_queue';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) !== $t) {
                return null;
            }
            return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM `{$t}` WHERE ID = %d AND applied_seq <> seq", $product));
        }

        /** The product's and its variations' wp_posts rows, post meta and category terms. */
        private function snapshot($product) {
            global $wpdb;
            $ids  = array_merge(array((int) $product), array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'product_variation' ORDER BY ID", $product))));
            $snap = array();
            foreach ($ids as $id) {
                $row  = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id), ARRAY_A);
                $meta = $wpdb->get_results($wpdb->prepare("SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d ORDER BY meta_key, meta_id", $id), ARRAY_N);
                $snap[$id] = array(
                    'post'  => $row,
                    'meta'  => array_map(function ($m) { return $m[0] . '=' . $m[1]; }, $meta),
                    'terms' => array_map('intval', $wpdb->get_col($wpdb->prepare("SELECT term_taxonomy_id FROM {$wpdb->term_relationships} WHERE object_id = %d ORDER BY term_taxonomy_id", $id))),
                );
            }
            return $snap;
        }

        /** Differences between a recorded snapshot and now, ignoring comment_count (comments may arrive). */
        private function snapshot_diff($was, $now) {
            $diff = array();
            foreach ($was as $id => $w) {
                if (!isset($now[$id])) {
                    $diff[] = "post {$id} no longer exists";
                    continue;
                }
                foreach ($w['post'] as $col => $val) {
                    if ($col !== 'comment_count' && (string) $now[$id]['post'][$col] !== (string) $val) {
                        $diff[] = sprintf("post %d %s is '%s', was '%s'", $id, $col, substr((string) $now[$id]['post'][$col], 0, 60), substr((string) $val, 0, 60));
                    }
                }
                $gone  = array_diff($w['meta'], $now[$id]['meta']);
                $added = array_diff($now[$id]['meta'], $w['meta']);
                foreach ($gone as $m) {
                    $diff[] = sprintf('post %d meta changed or removed: %s', $id, substr($m, 0, 80));
                }
                foreach ($added as $m) {
                    $diff[] = sprintf('post %d meta added or changed: %s', $id, substr($m, 0, 80));
                }
                if ($w['terms'] !== $now[$id]['terms']) {
                    $diff[] = "post {$id} terms changed";
                }
            }
            foreach (array_diff(array_keys($now), array_keys($was)) as $id) {
                $diff[] = "post {$id} is new";
            }
            return $diff;
        }

        private function journal_init($file, $product) {
            if (file_exists($file)) {
                $this->journal_read($file);
                return;
            }
            $ok = file_put_contents($file, wp_json_encode(array(
                'tool' => self::TOOL, 'version' => self::VERSION, 'site' => home_url('/'), 'blog_id' => get_current_blog_id(),
                'created' => gmdate('c'), 'product' => (int) $product, 'changes' => array(),
            ), JSON_PRETTY_PRINT));
            if (!$ok) {
                WP_CLI::error("Cannot write the journal {$file}; nothing was changed.", false);
                exit(3);
            }
        }

        private function journal_read($file) {
            $data = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
            if (!is_array($data) || !isset($data['changes'])) {
                WP_CLI::error("Cannot read the journal {$file}.", false);
                exit(3);
            }
            if ((int) $data['blog_id'] !== get_current_blog_id()) {
                WP_CLI::error(sprintf('The journal is for blog %d (%s); pass that site\'s --url.', $data['blog_id'], $data['site']), false);
                exit(3);
            }
            return $data;
        }

        private function journal_write($file, $data) {
            if (!file_put_contents($file . '.tmp', wp_json_encode($data, JSON_PRETTY_PRINT)) || !rename($file . '.tmp', $file)) {
                WP_CLI::error("Cannot update the journal {$file}.", false);
                exit(3);
            }
        }

        /** Record the product exactly as it is, before it is changed. */
        private function journal_add($file, $product, $status) {
            $data = $this->journal_read($file);
            $data['changes'][] = array(
                'product_id'  => (int) $product,
                'test_status' => $status,
                'recorded_at' => gmdate('c'),
                'changed_at'  => null,
                'restored_at' => null,
                'snapshot'    => $this->snapshot($product),
            );
            $this->journal_write($file, $data);
        }

        private function journal_index($data, $product, $status) {
            for ($i = count($data['changes']) - 1; $i >= 0; $i--) {
                if ((int) $data['changes'][$i]['product_id'] === (int) $product && $data['changes'][$i]['test_status'] === $status) {
                    return $i;
                }
            }
            return null;
        }

        private function journal_mark($file, $product, $status, $field) {
            $data = $this->journal_read($file);
            $i = $this->journal_index($data, $product, $status);
            if ($i !== null) {
                $data['changes'][$i][$field] = gmdate('c');
                $this->journal_write($file, $data);
            }
        }

        /**
         * Put a changed product back: its status through WordPress (so WooCommerce, term counts and Archives'
         * queue all hear of it), then every wp_posts column the change moved (modified dates, slug) directly, then
         * `wp ssa refresh` because that direct write bypasses Archives' hooks.
         */
        private function restore_change($file, $i) {
            global $wpdb;
            kses_remove_filters();
            $data    = $this->journal_read($file);
            $change  = $data['changes'][$i];
            $product = (int) $change['product_id'];
            $snap    = $change['snapshot'];
            $result  = array('ok' => false, 'fixed' => array(), 'problems' => array());
            if (!get_post($product)) {
                $result['problems'][] = "product {$product} no longer exists";
                return $result;
            }
            foreach ($snap as $id => $s) {
                $want = $s['post']['post_status'];
                $now  = get_post_status($id);
                if ($now === 'trash' && $want !== 'trash') {
                    $f = function () use ($want) { return $want; };
                    add_filter('wp_untrash_post_status', $f, PHP_INT_MAX);
                    wp_untrash_post($id);
                    remove_filter('wp_untrash_post_status', $f, PHP_INT_MAX);
                    clean_post_cache($id);
                }
                if (get_post_status($id) !== $want) {
                    wp_update_post(array('ID' => $id, 'post_status' => $want));
                    clean_post_cache($id);
                }
            }
            foreach ($snap as $id => $s) {
                $now = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id), ARRAY_A);
                $set = array();
                foreach ($s['post'] as $col => $val) {
                    if ($col !== 'ID' && $col !== 'comment_count' && (string) $now[$col] !== (string) $val) {
                        $set[$col] = $val;
                    }
                }
                if ($set) {
                    $wpdb->update($wpdb->posts, $set, array('ID' => $id));
                    clean_post_cache($id);
                    foreach (array_keys($set) as $col) {
                        $result['fixed'][] = "{$id}.{$col}";
                    }
                }
            }
            // Post meta the change added or removed (WordPress records the trashed slug in _wp_old_slug, for example):
            // put each key back to exactly the recorded values, written raw so serialised values stay as they were.
            foreach ($snap as $id => $s) {
                $now = $this->snapshot($product);
                $now_meta = isset($now[$id]) ? $now[$id]['meta'] : array();
                if ($now_meta === $s['meta']) {
                    continue;
                }
                $keys = array();
                foreach (array_merge(array_diff($s['meta'], $now_meta), array_diff($now_meta, $s['meta'])) as $m) {
                    $keys[substr($m, 0, strpos($m, '='))] = true;
                }
                foreach (array_keys($keys) as $key) {
                    $wpdb->delete($wpdb->postmeta, array('post_id' => $id, 'meta_key' => $key));
                    foreach ($s['meta'] as $m) {
                        if (strpos($m, $key . '=') === 0) {
                            $wpdb->insert($wpdb->postmeta, array('post_id' => $id, 'meta_key' => $key, 'meta_value' => substr($m, strlen($key) + 1)));
                        }
                    }
                    $result['fixed'][] = "{$id}.meta:{$key}";
                }
                wp_cache_delete($id, 'post_meta');
            }
            // Queue and apply the status change now, as the end of this request would, so the refresh below finds
            // nothing of this product still waiting.
            if (function_exists('sstr_tf_init_table_maintenance')) {
                sstr_tf_init_table_maintenance()->process_deferred_updates();
            }
            if ($result['fixed'] && class_exists('SPRO_Archives_Integration_Rebuild')) {
                $r = WP_CLI::runcommand('ssa refresh ' . implode(' ', array_map('intval', array_keys($snap))), array('launch' => false, 'exit_error' => false, 'return' => 'all'));
                if (is_object($r) && $r->return_code !== 0) {
                    $result['problems'][] = 'wp ssa refresh failed: ' . trim($r->stderr);
                }
            }
            foreach ($this->snapshot_diff($snap, $this->snapshot($product)) as $d) {
                $result['problems'][] = $d;
            }
            $result['ok'] = !$result['problems'];
            if ($result['ok']) {
                $data = $this->journal_read($file);
                $data['changes'][$i]['restored_at'] = gmdate('c');
                $data['changes'][$i]['restore_fixed'] = $result['fixed'];
                $this->journal_write($file, $data);
            }
            return $result;
        }

        // ------------------------------------------------------------------------------------------------------
        // Output
        // ------------------------------------------------------------------------------------------------------

        private function listing_key($spec) {
            return implode('|', array($spec['context']['type'] === 'shop' ? 'shop' : 'cat:' . $spec['context']['slug'], $spec['ordering'], $spec['variant'], 'p' . $spec['page']));
        }

        private function listing_label($spec) {
            $o = $spec['ordering'];
            if (strpos($o, 'meta:') === 0) {
                $m = $this->parse_meta_ordering($o);
                $o = sprintf('custom field %s %s%s, form %s', $m['key'], $m['order'], $m['numeric'] ? ' (numeric)' : '', $m['form']);
            } elseif ($o === 'default') {
                $o = 'default sorting (' . $spec['default'] . ')';
            }
            return sprintf('%s, %s, %s, page %d', $spec['context']['type'] === 'shop' ? 'shop' : 'category ' . $spec['context']['slug'], $o,
                $spec['variant'] === 'main' ? 'page query' : 'ids query', $spec['page']);
        }

        private function listing_url($spec) {
            if ($spec['context']['type'] === 'shop') {
                $url = get_post_type_archive_link('product');
            } else {
                $url = get_term_link((int) $spec['context']['term_id'], 'product_cat');
            }
            if (!is_string($url)) {
                return '';
            }
            if ($spec['page'] > 1) {
                $url = get_option('permalink_structure') ? trailingslashit($url) . 'page/' . $spec['page'] . '/' : add_query_arg('paged', $spec['page'], $url);
            }
            if ($spec['ordering'] !== 'default' && strpos($spec['ordering'], 'meta:') !== 0) {
                $url = add_query_arg('orderby', $spec['ordering'], $url);
            }
            return $url;
        }

        private function summarise($results) {
            $s = array('listings' => count($results), 'served' => 0, 'not_served' => 0, 'match' => 0, 'tie_order' => 0, 'mismatches' => 0, 'empty' => 0);
            foreach ($results as $r) {
                $r['served'] ? $s['served']++ : $s['not_served']++;
                if ($r['status'] === 'mismatch') {
                    $s['mismatches']++;
                } elseif ($r['status'] === 'tie-order') {
                    $s['tie_order']++;
                } else {
                    $s['match']++;
                }
                if (!$r['wordpress']['ids']) {
                    $s['empty']++;
                }
            }
            return $s;
        }

        private function print_results($results, $verbose) {
            $not_served = array();
            foreach ($results as $r) {
                if ($r['status'] === 'mismatch') {
                    WP_CLI::log('MISMATCH ' . $r['label'] . ($r['served'] ? '' : ' (not served by Archives)'));
                    foreach ($r['reasons'] as $reason) {
                        WP_CLI::log('    ' . $reason);
                    }
                    if ($r['url']) {
                        WP_CLI::log('    ' . $r['url']);
                    }
                } elseif ($verbose) {
                    WP_CLI::log(sprintf('%-8s %s%s', $r['status'] === 'tie-order' ? 'TIES' : 'ok', $r['label'], $r['served'] ? '' : ' (WordPress\'s own query; Archives did not serve it)'));
                }
                if ($r['status'] === 'tie-order' && !$verbose) {
                    WP_CLI::log('TIES     ' . $r['label'] . ': ' . implode('; ', $r['notes']));
                }
                if (!$r['served']) {
                    $o = $r['spec']['ordering'];
                    $not_served[$o] = isset($not_served[$o]) ? $not_served[$o] + 1 : 1;
                }
            }
            if ($not_served) {
                WP_CLI::log('');
                WP_CLI::log('Not served by Archives (WordPress answered these, so they compare WordPress with itself):');
                foreach ($not_served as $o => $n) {
                    WP_CLI::log(sprintf('  %s: %d listing%s', $o, $n, $n === 1 ? '' : 's'));
                }
            }
        }

        private function write_report($report, $file) {
            if ($file === '' || $file === null) {
                $file = getcwd() . '/archives-check-report-' . get_current_blog_id() . '-' . gmdate('Ymd-His') . '.json';
            }
            if (!file_put_contents($file, wp_json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))) {
                WP_CLI::warning("Could not write the report to {$file}.");
            }
            return $file;
        }

        private function finish($s, $file) {
            WP_CLI::log('');
            WP_CLI::log(sprintf('Compared %d listings: %d served by Archives, %d answered by WordPress itself.', $s['listings'], $s['served'], $s['not_served']));
            WP_CLI::log(sprintf('Matches: %d. Tie-order only: %d. Mismatches: %d.', $s['match'], $s['tie_order'], $s['mismatches']));
            WP_CLI::log("Report: {$file}");
            if ($s['mismatches']) {
                WP_CLI::log('Result: FAIL');
                exit(1);
            }
            if (!$s['served']) {
                WP_CLI::log('Result: INCONCLUSIVE (Archives served none of the listings)');
                exit(2);
            }
            WP_CLI::log('Result: PASS');
        }
    }

    WP_CLI::add_command('archives-check', 'SPRO_Archives_Check_Command');
}
