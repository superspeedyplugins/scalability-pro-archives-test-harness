<?php
/**
 * Seed a demo WooCommerce catalogue for testing the harness itself. THROWAWAY SITES ONLY.
 *
 *     wp eval-file tests/seed-demo-catalogue.php [<products>]
 *
 * Creates <products> products (default 300) across six categories, two of them child categories, with the ties
 * and edge cases that catch ordering faults: shared prices, sales, ratings, menu orders and publication dates, a
 * few duplicate titles, out-of-stock and backorder products, a hidden product, a private and a draft product, and
 * some variable products. Every product it creates carries the meta key _archives_harness_demo; the previous seed
 * (and only that) is deleted on the way in, and this seed is left in place afterwards.
 *
 * @license GPL-3.0-only
 */
if (!class_exists('WooCommerce')) {
    WP_CLI::error('WooCommerce must be active.');
}
$count = isset($args[0]) ? max(20, (int) $args[0]) : 300;

update_option('woocommerce_coming_soon', 'no');
update_option('woocommerce_store_pages_only', 'no');

foreach (get_posts(array('post_type' => array('product', 'product_variation'), 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_archives_harness_demo')) as $id) {
    wp_delete_post($id, true);
}

$term = function ($name, $slug, $parent = 0) {
    $t = term_exists($slug, 'product_cat');
    return $t ? (int) $t['term_id'] : (int) wp_insert_term($name, 'product_cat', array('slug' => $slug, 'parent' => $parent))['term_id'];
};
$cats = array(
    $term('Demo Coats', 'demo-coats'),
    $term('Demo Hats', 'demo-hats'),
    $term('Demo Shoes', 'demo-shoes'),
    $term('Demo Bags', 'demo-bags'),
);
$cats[] = $term('Demo Boots', 'demo-boots', $cats[2]);
$cats[] = $term('Demo Trainers', 'demo-trainers', $cats[2]);

for ($i = 0; $i < $count; $i++) {
    $variable = $i % 50 === 7;
    $p = $variable ? new WC_Product_Variable() : new WC_Product_Simple();
    // Two pairs of identical titles: a title sort has ties WordPress leaves unordered.
    $p->set_name(in_array($i, array(11, 12), true) ? 'Demo twin product' : sprintf('Demo product %03d', $i));
    $p->set_status($i === 5 ? 'private' : ($i === 6 ? 'draft' : 'publish'));
    $p->set_menu_order($i % 5);
    $cat_ids = array($cats[$i % 6]);
    if ($i % 4 === 0) {
        $cat_ids[] = $cats[($i + 1) % 6];
    }
    $p->set_category_ids(array_values(array_unique($cat_ids)));
    if (!$variable) {
        $price = (string) (10 + ($i % 37));
        $p->set_regular_price($price);
        if ($i % 9 === 0) {
            $p->set_sale_price((string) (8 + ($i % 37)));
        }
    }
    $p->set_total_sales(($i * 37) % 53);
    $p->set_stock_status($i % 4 === 1 ? 'outofstock' : ($i % 9 === 2 ? 'onbackorder' : 'instock'));
    if ($i === 3) {
        $p->set_catalog_visibility('hidden');
    }
    $p->set_date_created(sprintf('2026-%02d-%02d 10:00:00', 1 + ($i % 11), 1 + intdiv($i, 2) % 28));
    if ($i % 3 === 0) {
        $p->set_average_rating((string) (1 + ($i % 5)));
        $p->set_rating_counts(array(1 + ($i % 5) => 1 + ($i % 4)));
        $p->set_review_count(1 + ($i % 4));
    }
    if ($variable) {
        $a = new WC_Product_Attribute();
        $a->set_name('Colour');
        $a->set_options(array('Red', 'Blue'));
        $a->set_visible(true);
        $a->set_variation(true);
        $p->set_attributes(array($a));
    }
    $id = $p->save();
    update_post_meta($id, '_archives_harness_demo', '1');
    if ($variable) {
        foreach (array('Red' => 20 + $i % 7, 'Blue' => 25 + $i % 5) as $c => $price) {
            $v = new WC_Product_Variation();
            $v->set_parent_id($id);
            $v->set_attributes(array('colour' => $c));
            $v->set_regular_price((string) $price);
            $v->set_stock_status('instock');
            $vid = $v->save();
            update_post_meta($vid, '_archives_harness_demo', '1');
        }
        WC_Product_Variable::sync($id);
    }
}
wc_update_product_lookup_tables_column('min_max_price');
wc_update_product_lookup_tables_column('total_sales');
wc_update_product_lookup_tables_column('average_rating');
wc_update_product_lookup_tables_column('rating_count');
delete_transient('wc_term_counts');
WP_CLI::runcommand('term recount product_cat product_tag product_visibility', array('launch' => true, 'exit_error' => true));
wc_recount_all_terms();
WP_CLI::success("Seeded {$count} demo products in 6 categories.");
