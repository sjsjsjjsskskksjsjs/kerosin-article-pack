<?php
/** KEROSIN revision support. GPL-2.0-or-later. */
if (!defined('ABSPATH')) exit;

// OPP is experimental. Store the original data as text, never execute it.
function kap_read_opp_upload($f) {
    if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) return '';
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || filesize($f['tmp_name']) > 131072) kap_fail('OPP upload failed or exceeds 128 KiB');
    $raw = file_get_contents($f['tmp_name']);
    $obj = kap_json($raw, 'OPP');
    if (($obj['format'] ?? '') !== 'opp' || !is_string($obj['project'] ?? null) || trim($obj['project']) === '' || !is_int($obj['revision'] ?? null) || $obj['revision'] < 1) kap_fail('Expected experimental OPP object with format, project and positive integer revision');
    return $raw;
}
function kap_checked_meta($id, $key, $value) {
    update_post_meta($id, $key, wp_slash($value));
    if (get_post_meta($id, $key, true) !== $value) kap_fail('Could not verify metadata write: '.$key);
}
function kap_store_package_state($id, $pkg, $opp) {
    kap_checked_meta($id, '_kap_manifest', $pkg['manifest']);
    kap_checked_meta($id, '_kap_style', $pkg['style']);
    kap_checked_meta($id, '_kap_source_html', $pkg['html']);
    kap_checked_meta($id, '_kap_opp', $opp);
}
function kap_snapshot($id) {
    $post = get_post($id, ARRAY_A);
    if (!$post || $post['post_type'] !== 'post') kap_fail('Article not found');
    $cats = wp_get_post_categories($id); $tags = wp_get_post_tags($id, ['fields'=>'ids']);
    if (is_wp_error($cats) || is_wp_error($tags)) kap_fail('Could not read article terms');
    sort($cats); sort($tags);
    $meta = [];
    foreach (['_kap_id','_kap_fingerprint','_kap_state','_kap_sources','_kap_rights','_kap_manifest','_kap_style','_kap_source_html','_kap_opp','_kap_revision'] as $key) $meta[$key] = get_post_meta($id, $key, true);
    $fields = [];
    foreach (['ID','post_title','post_content','post_excerpt','post_name','post_status','post_date_gmt','post_modified_gmt'] as $key) $fields[$key] = $post[$key];
    return ['post'=>$fields,'categories'=>$cats,'tags'=>$tags,'thumbnail'=>(int)get_post_thumbnail_id($id),'metadata'=>$meta];
}
function kap_snapshot_hash($snapshot) {
    return hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
}
function kap_target($id) {
    if (!$id || !current_user_can('edit_post', $id)) kap_fail('Cannot edit existing article');
    if (!in_array(get_post_status($id), ['draft','publish','private'], true) || get_post_meta($id,'_kap_state',true) !== 'complete') kap_fail('Only completed draft, published or private articles may be replaced');
    if (get_post_status($id) === 'publish' && !current_user_can('publish_posts')) kap_fail('Cannot change a published article');
    return kap_snapshot($id);
}
function kap_archive($id, $snapshot) {
    $record = ['archive_id'=>wp_generate_uuid4(),'archived_at'=>gmdate('c'),'sha256'=>kap_snapshot_hash($snapshot),'snapshot'=>$snapshot];
    $meta_id = add_post_meta($id, '_kap_history', wp_slash($record));
    if (!$meta_id) kap_fail('Archive could not be saved; original article untouched');
    $saved = get_metadata_by_mid('post', $meta_id);
    if (!$saved || $saved->meta_value !== $record) kap_fail('Archive could not be verified; original article untouched');
    return $record['archive_id'];
}
function kap_replace($pkg, $clean, $opp, $expected, $expected_package, $expected_opp) {
    $m = $pkg['manifest']; $finger = $pkg['fingerprint'];
    if (!is_string($expected) || !is_string($expected_package) || !is_string($expected_opp) || !hash_equals($finger, $expected_package) || !hash_equals(hash('sha256',$opp), $expected_opp)) kap_fail('Validate this exact article and OPP file before replacing');
    $key = 'kap_lock_'.hash('sha256',$m['id']); $token = wp_generate_uuid4();
    if (!add_option($key, ['token'=>$token,'time'=>time()], '', 'no')) kap_fail('Import is locked; retry after review');
    try {
        $id = kap_find_post($m['id']); $old = kap_target($id);
        if (!hash_equals(kap_snapshot_hash($old), $expected)) kap_fail('Article changed since validation. Validate again; nothing overwritten');
        if ($old['metadata']['_kap_fingerprint'] === $finger && $old['metadata']['_kap_opp'] === $opp) return ['id'=>$id,'reused'=>true,'warnings'=>[]];
        require_once ABSPATH.'wp-admin/includes/file.php'; require_once ABSPATH.'wp-admin/includes/media.php'; require_once ABSPATH.'wp-admin/includes/image.php';
        $media = [];
        // Namespace attachments by package fingerprint; older images remain untouched.
        foreach ($m['assets'] as $a) $media[$a['path']] = kap_media($id, $a, $pkg, $finger);
        $body = kap_render_html($clean, $m, $pkg['style'], $pkg['images'], $media);
        $warnings = []; $cats = [];
        foreach ($m['categories'] ?? [] as $c) { $term = get_term_by('name',$c,'category'); if ($term) $cats[] = (int)$term->term_id; else $warnings[] = 'Category not found (not created): '.$c; }
        // Check again after media preparation. WordPress/editor writes do not share our lock.
        $fresh = kap_target($id);
        if (!hash_equals(kap_snapshot_hash($fresh), $expected)) kap_fail('Article changed during preparation. Original content was not replaced; imported media may remain');
        $archive = kap_archive($id, $fresh);
        if (!hash_equals(kap_snapshot_hash(kap_target($id)), $expected)) kap_fail('Article changed after archive. Not replaced; archive and media may remain');
        $data = ['ID'=>$id,'post_title'=>sanitize_text_field($m['title']),'post_content'=>$body,'post_excerpt'=>sanitize_textarea_field($m['excerpt']??'')];
        if ($cats) $data['post_category'] = $cats;
        if (array_key_exists('tags',$m)) $data['tags_input'] = array_map('sanitize_text_field',$m['tags']);
        // From here, a partial failure requires manual review; never report success.
        kap_checked_meta($id, '_kap_state', 'revision-pending');
        $result = wp_update_post(wp_slash($data), true);
        if (is_wp_error($result) || !$result) kap_fail('Article save failed. Previous snapshot is archived: '.$archive);
        if (get_post_status($id) !== $old['post']['post_status'] || get_post_field('post_content',$id,'raw') !== $body) kap_fail('Unexpected status or content after save. Inspect archived snapshot: '.$archive);
        if (isset($m['cover']) && !set_post_thumbnail($id,$media[$m['cover']]) && (int)get_post_thumbnail_id($id)!==$media[$m['cover']]) $warnings[] = 'Could not set featured image';
        kap_store_package_state($id, $pkg, $opp);
        kap_checked_meta($id, '_kap_sources', $m['sources']??[]);
        kap_checked_meta($id, '_kap_rights', sanitize_textarea_field($m['rights']??''));
        kap_checked_meta($id, '_kap_revision', (string)(max(1,(int)$old['metadata']['_kap_revision'])+1));
        kap_checked_meta($id, '_kap_fingerprint', $finger);
        kap_checked_meta($id, '_kap_state', 'complete');
        if ($old['metadata']['_kap_opp'] === '') $warnings[] = 'Previous OPP JSON was not stored by the earlier importer. Keep any separately saved OPP file.';
        if ($opp === '') $warnings[] = 'No new OPP JSON attached; current record is absent (old record remains archived).';
        return ['id'=>$id,'reused'=>false,'warnings'=>$warnings,'archive'=>$archive];
    } finally { $v = get_option($key); if (is_array($v) && ($v['token']??'') === $token) delete_option($key); }
}
function kap_import_new($pkg, $clean, $opp, $copy = false) {
    if ($copy) {
        $suffix = '-copy-'.substr(str_replace('-','',wp_generate_uuid4()),0,12);
        foreach (['id','slug'] as $key) $pkg['manifest'][$key] = rtrim(substr($pkg['manifest'][$key],0,100-strlen($suffix)),'-').$suffix;
        $pkg['fingerprint'] = hash('sha256',json_encode([$pkg['manifest'],$pkg['style'],hash('sha256',$pkg['html'])],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }
    $result = kap_import($pkg,$clean,$opp);
    if ($result['reused'] && $opp !== '' && get_post_meta($result['id'],'_kap_opp',true) !== $opp) kap_fail('Article already imported; validate and replace to change attached OPP record');
    return $result;
}
// Deliberately private export: snapshots can contain unpublished or sensitive material.
add_action('admin_post_kap_export_history', function () {
    $id = absint($_GET['post_id']??0);
    if (!kap_allowed() || !current_user_can('edit_post',$id)) wp_die('Not authorized');
    check_admin_referer('kap_export_history_'.$id);
    if (!get_post_meta($id,'_kap_id',true)) wp_die('Not an imported article');
    $record = ['format'=>'kerosin.history','version'=>1,'current'=>kap_snapshot($id),'history'=>get_post_meta($id,'_kap_history',false)];
    $json = wp_json_encode($record, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) wp_die('Could not encode history');
    nocache_headers(); header('Content-Type: application/json; charset=utf-8'); header('Content-Disposition: attachment; filename="kerosin-history-'.$id.'.json"'); header('X-Content-Type-Options: nosniff'); echo $json; exit;
});
function kap_history_link($id) {
    return wp_nonce_url(admin_url('admin-post.php?action=kap_export_history&post_id='.(int)$id),'kap_export_history_'.$id);
}
