<?php
/** Private, short-lived, single-upload review sessions. GPL-2.0-or-later. */
if (!defined('ABSPATH')) exit;
const KAP_STAGE_TTL = 1800;
const KAP_STAGE_LIMIT = 12;

function kap_stage_inside($path, $root) {
    $path = rtrim(str_replace('\\','/',$path),'/').'/';
    $root = rtrim(str_replace('\\','/',$root),'/').'/';
    return strpos($path,$root) === 0;
}
function kap_stage_root($create = true) {
    // Never use the Media Library or a publicly served uploads directory for packages.
    $tmp = realpath(sys_get_temp_dir());
    if (!$tmp || !is_dir($tmp) || !is_writable($tmp)) kap_fail('Private temporary storage is unavailable. Contact your host.');
    $roots = [ABSPATH, defined('WP_CONTENT_DIR') ? WP_CONTENT_DIR : '', $_SERVER['DOCUMENT_ROOT']??''];
    if (function_exists('wp_get_upload_dir')) $roots[] = wp_get_upload_dir()['basedir']??'';
    foreach ($roots as $root) {
        $real = $root ? realpath($root) : false;
        if ($real && kap_stage_inside($tmp,$real)) kap_fail('Temporary storage is inside a web directory. Configure a private PHP temporary directory.');
    }
    $root = $tmp.DIRECTORY_SEPARATOR.'kerosin-review-'.hash('sha256',ABSPATH.'|'.get_current_blog_id().'|'.wp_salt('auth'));
    if (!$create && !file_exists($root) && !is_link($root)) return '';
    if (!is_dir($root) && !@mkdir($root,0700) && !is_dir($root)) kap_fail('Could not create private review storage');
    clearstatcache(true,$root);
    if (is_link($root) || !is_dir($root) || (fileperms($root)&0077)!==0) kap_fail('Review storage is not private');
    return $root;
}
function kap_stage_token($token) { return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/D',$token) === 1; }
function kap_stage_path($root,$token) {
    if (!kap_stage_token($token)) kap_fail('Invalid review session');
    return $root.DIRECTORY_SEPARATOR.$token;
}
function kap_stage_session() {
    $session = wp_get_session_token();
    if (!is_string($session) || $session === '') kap_fail('Sign in again before uploading an article');
    return hash('sha256',$session);
}
function kap_stage_meta($handle) {
    rewind($handle);
    $raw = stream_get_contents($handle,524289);
    if (!is_string($raw) || strlen($raw)>524288) kap_fail('Invalid review metadata');
    $meta = json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    if (!is_array($meta) || !isset($meta['expires'],$meta['user'],$meta['session'],$meta['zip_hash'],$meta['opp'],$meta['review']) || !is_int($meta['expires']) || !is_int($meta['user']) || !is_string($meta['session']) || !is_string($meta['zip_hash']) || !is_string($meta['opp']) || !is_array($meta['review'])) kap_fail('Invalid review metadata');
    return $meta;
}
function kap_stage_remove_locked($dir) {
    // Fixed filenames, no recursion and no user-controlled filesystem paths.
    foreach (['article.zip','review.json'] as $name) {
        $file = $dir.DIRECTORY_SEPARATOR.$name;
        if (is_file($file) || is_link($file)) @unlink($file);
    }
    @rmdir($dir);
}
function kap_stage_cleanup($token) {
    if (!kap_stage_token($token)) return;
    try { $root = kap_stage_root(false); } catch(Throwable $e) { return; }
    if (!$root) return;
    $dir = kap_stage_path($root,$token);
    if (!is_dir($dir) || is_link($dir)) return;
    $file = $dir.DIRECTORY_SEPARATOR.'review.json';
    if (!is_file($file) || is_link($file)) {
        if ((int)@filemtime($dir)+KAP_STAGE_TTL<=time()) kap_stage_remove_locked($dir);
        return;
    }
    $h = @fopen($file,'rb'); if (!$h) return;
    if (!flock($h,LOCK_EX|LOCK_NB)) { fclose($h); return; }
    try {
        try { $expired = kap_stage_meta($h)['expires']<=time(); }
        catch(Throwable $e) { $expired = (int)@filemtime($file)+KAP_STAGE_TTL<=time(); }
        if ($expired) kap_stage_remove_locked($dir);
    } finally { flock($h,LOCK_UN); fclose($h); }
}
add_action('kap_expire_review','kap_stage_cleanup',10,1);
function kap_stage_create($file,$opp,$review) {
    $root = kap_stage_root();
    $owner = (int)get_current_user_id(); $session = kap_stage_session();
    if (!$owner || !is_file($file) || filesize($file)>KAP_MAX_ZIP || !is_string($opp) || strlen($opp)>131072) kap_fail('Invalid review upload');
    $guard_path = $root.DIRECTORY_SEPARATOR.'.lock';
    if (is_link($guard_path)) kap_fail('Invalid private storage');
    $guard = @fopen($guard_path,'c+b');
    if (!$guard || !flock($guard,LOCK_EX|LOCK_NB)) { if ($guard) fclose($guard); kap_fail('Another review is being prepared. Try again.'); }
    $dir = ''; $token = ''; $scheduled = false;
    try {
        @chmod($guard_path,0600);
        $count = 0;
        foreach (new DirectoryIterator($root) as $entry) {
            $name = $entry->getFilename(); if (!kap_stage_token($name)) continue;
            kap_stage_cleanup($name);
            if (is_dir(kap_stage_path($root,$name))) $count++;
        }
        if ($count>=KAP_STAGE_LIMIT) kap_fail('Too many active reviews. Cancel an existing review or wait for expiry.');
        $token = bin2hex(random_bytes(32)); $candidate = kap_stage_path($root,$token);
        if (!@mkdir($candidate,0700)) kap_fail('Could not create review session');
        $dir = $candidate;
        $zip = $dir.DIRECTORY_SEPARATOR.'article.zip';
        if (!@copy($file,$zip) || !@chmod($zip,0600)) kap_fail('Could not retain uploaded package privately');
        $zip_hash = hash_file('sha256',$zip); $original_hash = hash_file('sha256',$file);
        if (!is_string($zip_hash) || !is_string($original_hash) || !hash_equals($original_hash,$zip_hash)) kap_fail('Staged package verification failed');
        $meta = ['expires'=>time()+KAP_STAGE_TTL,'user'=>$owner,'session'=>$session,'zip_hash'=>$zip_hash,'opp'=>$opp,'review'=>$review];
        $raw = json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if (strlen($raw)>524288 || file_put_contents($dir.DIRECTORY_SEPARATOR.'review.json',$raw,LOCK_EX)!==strlen($raw) || !@chmod($dir.DIRECTORY_SEPARATOR.'review.json',0600)) kap_fail('Could not retain review metadata');
        $scheduled = wp_schedule_single_event($meta['expires'],'kap_expire_review',[$token]);
        if ($scheduled !== true) kap_fail('Could not schedule private upload cleanup');
        return $token;
    } catch(Throwable $e) {
        if ($dir) kap_stage_remove_locked($dir);
        throw $e;
    } finally { flock($guard,LOCK_UN); fclose($guard); }
}
function kap_stage_open($token) {
    $root = kap_stage_root(false);
    if (!$root) kap_fail('Review expired or no longer exists. Choose the files again.');
    $dir = kap_stage_path($root,$token);
    $file = $dir.DIRECTORY_SEPARATOR.'review.json';
    if (!is_dir($dir) || is_link($dir) || !is_file($file) || is_link($file)) kap_fail('Review expired or no longer exists. Choose the files again.');
    $h = @fopen($file,'rb');
    if (!$h || !flock($h,LOCK_EX|LOCK_NB)) { if ($h) fclose($h); kap_fail('This review is busy or unavailable.'); }
    try {
        $meta = kap_stage_meta($h);
        if ($meta['user']!==(int)get_current_user_id() || !hash_equals($meta['session'],kap_stage_session())) kap_fail('Review belongs to another login session');
        if ($meta['expires']<=time()) { kap_stage_remove_locked($dir); kap_fail('Review expired. Choose the files again.'); }
        $zip = $dir.DIRECTORY_SEPARATOR.'article.zip';
        if (!is_file($zip) || is_link($zip) || filesize($zip)>KAP_MAX_ZIP || !hash_equals($meta['zip_hash'],(string)hash_file('sha256',$zip))) kap_fail('Staged package is missing or changed. Choose the files again.');
        return ['handle'=>$h,'dir'=>$dir,'zip'=>$zip,'meta'=>$meta,'token'=>$token];
    } catch(Throwable $e) { flock($h,LOCK_UN); fclose($h); throw $e; }
}
function kap_stage_close($stage,$consume = false) {
    if ($consume) {
        kap_stage_remove_locked($stage['dir']);
        wp_clear_scheduled_hook('kap_expire_review',[$stage['token']]);
    }
    flock($stage['handle'],LOCK_UN); fclose($stage['handle']);
}

// Compute available actions on the server. An uploaded package is still only data.
function kap_make_review($pkg,$opp){
    $m=$pkg['manifest'];$target=kap_find_post($m['id']);
    $review=['title'=>$m['title'],'package_id'=>$m['id'],'images'=>count($m['assets']),'rights'=>$m['rights']??'',
        'package'=>$pkg['fingerprint'],'opp'=>hash('sha256',$opp),'has_opp'=>$opp!=='','kind'=>'new','target'=>0];
    if(!$target){
        $collision=get_page_by_path($m['slug'],OBJECT,'post');
        if($collision){$review['kind']='copy_only';$review['reason']='A different article already uses this slug. You can create a separate draft.';}
        return $review;
    }
    $review['target']=$target;
    if(!current_user_can('edit_post',$target)){$review['kind']='copy_only';$review['target']=0;$review['reason']='The existing article cannot be edited with your current permissions.';return $review;}
    $review['current_title']=get_post_field('post_title',$target,'raw');$review['status']=get_post_status($target);
    $state=get_post_meta($target,'_kap_state',true);$finger=get_post_meta($target,'_kap_fingerprint',true);
    if($state==='pending'&&$review['status']==='draft'&&$finger===$pkg['fingerprint']){$review['kind']='resume';return $review;}
    try{$snapshot=kap_target($target);}catch(RuntimeException $e){$review['kind']='copy_only';$review['reason']=$e->getMessage();return $review;}
    $old_opp=$snapshot['metadata']['_kap_opp'];
    $review['expected']=kap_snapshot_hash($snapshot);
    $review['kind']=($finger===$pkg['fingerprint']&&($opp===''||$old_opp===$opp))?'existing':'replace';
    $review['missing_opp']=$old_opp!==''&&$opp==='';
    return $review;
}
