<?php
/**
 * Plugin Name: KEROSIN Article Pack
 * Description: Import portable, data-only article ZIPs with media and design tokens as WordPress drafts; archive and explicitly replace existing articles.
 * Version: 0.2.1
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: kerosin-article-pack
 */
if (!defined('ABSPATH')) exit;
require_once __DIR__.'/format.php';
require_once __DIR__.'/revisions.php';
require_once __DIR__.'/staging.php';
function kap_allowed(){return current_user_can('manage_options')&&current_user_can('edit_posts')&&current_user_can('upload_files');}
function kap_allowed_html(){
    $tags=[];foreach(explode(' ','p h2 h3 h4 h5 h6 strong b em i del s u small mark sub sup ul ol li blockquote pre code table thead tbody tfoot tr th td figure figcaption div span hr br dl dt dd') as $tag)$tags[$tag]=[];
    $tags['a']=['href'=>true,'title'=>true];$tags['img']=['src'=>true,'alt'=>true,'loading'=>true,'decoding'=>true];
    $tags['ol']['start']=true;$tags['th']=['scope'=>true,'colspan'=>true,'rowspan'=>true];$tags['td']=['colspan'=>true,'rowspan'=>true];
    $tags['code']['class']=true;$tags['pre']['class']=true;
    return $tags;
}
function kap_clean_html($html,$m){
    // Do not let ZIP authors inject WordPress blocks, shortcodes, scripts or external image requests.
    $html=preg_replace('/<!--[\s\S]*?-->/','',$html);
    if(strpos($html,'<!--')!==false || strpos($html,'-->')!==false || preg_match('~<\s*/?\s*(script|style|iframe|object|embed|form|input|button|svg|math|link|meta|base|video|audio|source)\b~i',$html))kap_fail('Executable or unsupported HTML in article');
    $clean=wp_kses($html,kap_allowed_html(),['http','https','mailto']);
    if(strpos($clean,'<!--')!==false || strpos($clean,'-->')!==false)kap_fail('HTML comments not allowed');
    $assets=[];foreach($m['assets'] as $a)$assets[$a['path']]=$a;
    $used=[];$stack=[];$t=new WP_HTML_Tag_Processor($clean);
    while($t->next_tag(['tag_closers'=>'visit'])){
        $tag=$t->get_tag();
        if($t->is_tag_closer()){if(!$stack || array_pop($stack)!==$tag)kap_fail('Unbalanced HTML: '.$tag);continue;}
        if(!in_array($tag,['IMG','BR','HR'],true))$stack[]=$tag;
        if($tag==='IMG'){$p=$t->get_attribute('src');if(!is_string($p)||!isset($assets[$p]))kap_fail('Image src must match a manifest asset: '.(is_string($p)?$p:'(missing)'));$used[$p]=true;$t->set_attribute('alt',$assets[$p]['alt']);}
        if($tag==='CODE'||$tag==='PRE'){$class=$t->get_attribute('class');if(!is_string($class)||!preg_match('/\Alanguage-[a-zA-Z0-9_+-]{1,30}\z/D',$class))$t->remove_attribute('class');}
    }
    if($stack)kap_fail('Unclosed HTML tags');
    if(isset($m['cover']))$used[$m['cover']]=true;
    foreach($assets as $p=>$a)if(!isset($used[$p]))kap_fail('Unused asset: '.$p);
    // Encode literal brackets, including code samples; WordPress must not execute a shortcode from a package.
    return str_replace(['[',']'],['&#91;','&#93;'],$t->get_updated_html());
}
function kap_fonts(){return ['inherit'=>'inherit','system'=>'system-ui,-apple-system,BlinkMacSystemFont,Arial,sans-serif','serif'=>'Georgia,Times New Roman,serif','mono'=>'ui-monospace,Menlo,Consolas,monospace'];}
function kap_render_html($clean,$m,$s,$images,$media){
    $fonts=kap_fonts();$t=new WP_HTML_Tag_Processor($clean);
    $rules=['max-width:'.($s['max_width_px']??920).'px','margin-left:auto','margin-right:auto','line-height:'.($s['line_height']??1.65)];
    if(isset($s['font']))$rules[]='font-family:'.$fonts[$s['font']];
    if(isset($s['font_size_px']))$rules[]='font-size:'.$s['font_size_px'].'px';
    if(isset($s['text_color']))$rules[]='color:'.$s['text_color'];
    while($t->next_tag()){
        $tag=$t->get_tag();$css=[];
        if($tag==='IMG'){
            $p=$t->get_attribute('src');if(!isset($media[$p]))kap_fail('Missing imported image');
            $id=$media[$p];$url=wp_get_attachment_url($id);if(!$url)kap_fail('Missing media URL');
            $t->set_attribute('src',$url);$t->set_attribute('class','wp-image-'.$id);$t->set_attribute('width',(string)$images[$p]['width']);$t->set_attribute('height',(string)$images[$p]['height']);$t->set_attribute('loading','lazy');$t->set_attribute('decoding','async');
            $css=['max-width:100%','height:auto','display:block'];
        }elseif(preg_match('/\AH[2-6]\z/',$tag)){
            if(isset($s['heading_font']))$css[]='font-family:'.$fonts[$s['heading_font']];
            if(isset($s['heading_color']))$css[]='color:'.$s['heading_color'];
            $css[]='line-height:1.2';$css[]='margin-top:1.7em';
        }elseif($tag==='A' && isset($s['accent']))$css[]='color:'.$s['accent'];
        elseif($tag==='PRE'||$tag==='CODE'){
            $css[]='font-family:'.$fonts[$s['code_font']??'mono'];
            if($tag==='PRE'){$css[]='overflow-x:auto';$css[]='white-space:pre';$css[]='padding:1em';$css[]='border-radius:6px';if(isset($s['code_background']))$css[]='background-color:'.$s['code_background'];}
            if(isset($s['code_color']))$css[]='color:'.$s['code_color'];
        }elseif($tag==='FIGURE')$css=['margin:1.5em 0','max-width:100%'];
        elseif($tag==='FIGCAPTION')$css=['font-size:0.875em','line-height:1.45','margin-top:0.5em'];
        elseif($tag==='TABLE')$css=['display:block','overflow-x:auto','max-width:100%','border-collapse:collapse'];
        elseif($tag==='TH'||$tag==='TD')$css=['padding:0.5em','text-align:left','border-bottom:1px solid #888888'];
        if($css)$t->set_attribute('style',implode(';',$css));
    }
    // Static core HTML block: no plugin-specific frontend dependency. Styles are server-generated only.
    return "<!-- wp:html -->\n<div class=\"kerosin-article\" style=\"".esc_attr(implode(';',$rules))."\">\n".$t->get_updated_html()."\n</div>\n<!-- /wp:html -->";
}
function kap_find_post($id){
    $posts=get_posts(['post_type'=>'post','post_status'=>array_keys(get_post_stati()),'posts_per_page'=>2,'fields'=>'ids','meta_key'=>'_kap_id','meta_value'=>$id,'suppress_filters'=>true]);
    if(count($posts)>1)kap_fail('Multiple posts with package id; manual review required');return $posts?(int)$posts[0]:0;
}
function kap_media($post_id,$a,$pkg,$namespace=''){
    $p=$a['path'];$hash=$a['sha256'];$asset_key=$namespace!==''?$namespace.':'.$p:$p;
    $existing=get_posts(['post_type'=>'attachment','post_status'=>'inherit','post_parent'=>$post_id,'posts_per_page'=>2,'fields'=>'ids','meta_key'=>'_kap_asset_path','meta_value'=>$asset_key,'suppress_filters'=>true]);
    if(count($existing)>1)kap_fail('Duplicate media for '.$p);
    if($existing){$id=(int)$existing[0];if(get_post_meta($id,'_kap_asset_sha256',true)!==$hash || !wp_get_attachment_url($id))kap_fail('Previously imported image differs or missing: '.$p);return $id;}
    $raw=($pkg['read'])($p);kap_image_info($raw,$a);
    $tmp=wp_tempnam(basename($p));if(!$tmp)kap_fail('Cannot create temporary image');
    try{
        if(file_put_contents($tmp,$raw)!==strlen($raw))kap_fail('Cannot write temporary image');unset($raw);
        $type=wp_check_filetype_and_ext($tmp,basename($p));if(empty($type['type'])||$type['type']!==$pkg['images'][$p]['mime'])kap_fail('WordPress rejects image type: '.$p);
        $caption=$a['caption']??'';if(!empty($a['credit']))$caption.=($caption?' — ':'').$a['credit'];
        $id=media_handle_sideload(['name'=>basename($p),'tmp_name'=>$tmp,'error'=>UPLOAD_ERR_OK,'size'=>filesize($tmp),'type'=>$pkg['images'][$p]['mime']],$post_id,null,['post_title'=>sanitize_text_field(pathinfo($p,PATHINFO_FILENAME)),'post_excerpt'=>sanitize_textarea_field($caption)]);
        if(is_wp_error($id))kap_fail('Media import: '.$id->get_error_message());
        update_post_meta($id,'_wp_attachment_image_alt',sanitize_text_field($a['alt']));update_post_meta($id,'_kap_asset_sha256',$hash);update_post_meta($id,'_kap_asset_path',$asset_key);
        return (int)$id;
    }finally{if(is_file($tmp))@unlink($tmp);}
}
function kap_import($pkg,$clean,$opp=''){
    $m=$pkg['manifest'];$finger=$pkg['fingerprint'];$key='kap_lock_'.hash('sha256',$m['id']);$token=wp_generate_uuid4();
    if(!add_option($key,['token'=>$token,'time'=>time()],'','no'))kap_fail('Import is locked. Do not run imports concurrently. See recovery instructions.');
    try{
        $id=kap_find_post($m['id']);
        if($id){
            if(!current_user_can('edit_post',$id))kap_fail('Cannot edit existing package post');
            if(get_post_meta($id,'_kap_fingerprint',true)!==$finger)kap_fail('Same package ID has different content. Existing post was not changed.');
            if(get_post_meta($id,'_kap_state',true)==='complete')return ['id'=>$id,'reused'=>true];
            if(get_post_status($id)!=='draft'||get_post_meta($id,'_kap_state',true)!=='pending')kap_fail('Incomplete import or replacement. Manual review required.');
        }else{
            if(get_page_by_path($m['slug'],OBJECT,'post'))kap_fail('A post with this slug already exists. Review it instead of creating duplicates.');
            $id=wp_insert_post(wp_slash(['post_type'=>'post','post_status'=>'draft','post_title'=>sanitize_text_field($m['title']),'post_name'=>$m['slug'],'post_excerpt'=>sanitize_textarea_field($m['excerpt']??''),'post_content'=>'','meta_input'=>['_kap_id'=>$m['id'],'_kap_fingerprint'=>$finger,'_kap_state'=>'pending']]),true);
            if(is_wp_error($id))kap_fail($id->get_error_message());if(!$id)kap_fail('Cannot create draft');
        }
        require_once ABSPATH.'wp-admin/includes/file.php';require_once ABSPATH.'wp-admin/includes/media.php';require_once ABSPATH.'wp-admin/includes/image.php';
        $media=[];foreach($m['assets'] as $a)$media[$a['path']]=kap_media($id,$a,$pkg);
        $body=kap_render_html($clean,$m,$pkg['style'],$pkg['images'],$media);
        $old=get_post_field('post_content',$id,'raw');if($old!==''&&$old!==$body)kap_fail('Draft was edited or filtered. Import will not overwrite it.');
        $cats=[];$warnings=[];foreach($m['categories']??[] as $c){$term=get_term_by('name',$c,'category');if($term)$cats[]=(int)$term->term_id;else $warnings[]='Category not found (not created): '.$c;}
        $data=['ID'=>$id,'post_content'=>$body];if($cats)$data['post_category']=$cats;
        $result=wp_update_post(wp_slash($data),true);if(is_wp_error($result)||!$result)kap_fail('Could not save article');
        if(get_post_status($id)!=='draft')kap_fail('Unexpected post status after save; review manually');
        if(!empty($m['tags'])){$r=wp_set_post_tags($id,array_map('sanitize_text_field',$m['tags']),false);if(is_wp_error($r))$warnings[]='Could not apply tags: '.$r->get_error_message();}
        if(isset($m['cover']) && !set_post_thumbnail($id,$media[$m['cover']]) && (int)get_post_thumbnail_id($id)!==$media[$m['cover']])$warnings[]='Could not set featured image';
        kap_checked_meta($id,'_kap_sources',$m['sources']??[]);kap_checked_meta($id,'_kap_rights',sanitize_textarea_field($m['rights']??''));kap_store_package_state($id,$pkg,$opp);kap_checked_meta($id,'_kap_revision','1');kap_checked_meta($id,'_kap_state','complete');
        return ['id'=>(int)$id,'reused'=>false,'warnings'=>$warnings];
    }finally{$v=get_option($key);if(is_array($v)&&($v['token']??'')===$token)delete_option($key);}
}
add_action('admin_menu',function(){add_management_page('KEROSIN Article Pack','Article Pack','manage_options','kerosin-article-pack','kap_page');});
function kap_page(){
    if(!kap_allowed())wp_die('Not authorized');
    $message=null;$result=null;$error=null;$review=null;$stage_token='';$expires=0;
    if($_SERVER['REQUEST_METHOD']==='POST'&&isset($_POST['kap_action'])){
        check_admin_referer('kap_upload');$pkg=null;$stage=null;$consume=false;
        try{
            $action=$_POST['kap_action'];
            if(!is_string($action))kap_fail('Unknown action');
            if($action==='review'||$action==='unlock'){
                $f=$_FILES['kap_zip']??null;if(!$f||$f['error']!==UPLOAD_ERR_OK||!is_uploaded_file($f['tmp_name']))kap_fail('ZIP upload failed; check hosting upload limit');
                $pkg=kap_open_package($f['tmp_name']);$clean=kap_clean_html($pkg['html'],$pkg['manifest']);$m=$pkg['manifest'];
                if($action==='unlock'){
                    $key='kap_lock_'.hash('sha256',$m['id']);$lock=get_option($key);
                    if(!is_array($lock)||!isset($lock['time'])||time()-(int)$lock['time']<1800)kap_fail('No lock older than 30 minutes.');
                    delete_option($key);$message='Stale lock cleared. No posts or media changed.';
                }else{
                    $opp=kap_read_opp_upload($_FILES['kap_opp']??null);
                    $candidate=kap_make_review($pkg,$opp);
                    $stage_token=kap_stage_create($f['tmp_name'],$opp,$candidate);$review=$candidate;$expires=time()+KAP_STAGE_TTL;
                    $message='Upload checked and ready. Choose what to do next.';
                }
            }elseif(in_array($action,['import','copy','replace','cancel','recheck'],true)){
                $token=$_POST['kap_stage']??'';$stage=kap_stage_open($token);
                $stage_token=$token;$review=$stage['meta']['review'];$expires=$stage['meta']['expires'];$opp=$stage['meta']['opp'];
                if($action==='cancel'){$consume=true;$message='Upload discarded. No article was changed.';}
                else{
                    // Validate the retained bytes again; do not trust browser-supplied review fields.
                    $pkg=kap_open_package($stage['zip']);$clean=kap_clean_html($pkg['html'],$pkg['manifest']);
                    if(!hash_equals($review['package'],$pkg['fingerprint'])||!hash_equals($review['opp'],hash('sha256',$opp)))kap_fail('Retained package differs from reviewed content');
                    if($action==='recheck'){
                        $candidate=kap_make_review($pkg,$opp);
                        $next=kap_stage_create($stage['zip'],$opp,$candidate);
                        $consume=true;$stage_token=$next;$review=$candidate;$expires=time()+KAP_STAGE_TTL;
                        $message='Article state checked again. Review the available actions.';
                    }elseif($action==='replace'){
                        if($review['kind']!=='replace'||($_POST['kap_confirm']??'')!=='yes')kap_fail('Explicit update confirmation required');
                        $result=kap_replace($pkg,$clean,$opp,$review['expected'],$review['package'],$review['opp']);
                        $consume=true;$message=$result['reused']?'Already imported; no changes made.':'Article updated. Previous snapshot archived; post ID, URL and publication status retained.';
                    }elseif($action==='copy'||($action==='import'&&in_array($review['kind'],['new','resume'],true))){
                        $result=kap_import_new($pkg,$clean,$opp,$action==='copy');
                        $consume=true;$message=$result['reused']?'Already imported; no changes made.':'Draft created. Review and publish in WordPress.';
                    }else kap_fail('This action is not available for the reviewed upload');
                }
            }else kap_fail('Unknown action');
        }catch(Throwable $e){$error=$e->getMessage();}
        finally{
            if($pkg)$pkg['zip']->close();
            if($stage)kap_stage_close($stage,$consume);
            if($consume&&$action!=='recheck'){$review=null;$stage_token='';}
        }
    }
    ?>
    <div class="wrap" style="max-width:860px"><h1>KEROSIN / Article Pack <small style="font-size:14px">0.2.1</small></h1>
    <p>Upload once, review the package, then choose how to proceed. New articles are drafts. Updating a published article changes it live after private archival. No theme changes or external downloads.</p>
    <?php if(!class_exists('ZipArchive')): ?><div class="notice notice-error"><p>PHP ZipArchive is missing. Enable it at your host.</p></div><?php endif; ?>
    <?php if($error): ?><div class="notice notice-error"><p><?php echo esc_html($error); ?></p></div><?php endif; ?>
    <?php if($message): ?><div class="notice notice-success"><p><?php echo esc_html($message); ?></p></div><?php endif; ?>
    <?php if($result): ?><p><a class="button button-primary" href="<?php echo esc_url(get_edit_post_link($result['id'],'raw')); ?>">Open post / review</a> <a class="button" href="<?php echo esc_url(kap_history_link($result['id'])); ?>">Export private history</a></p><?php foreach($result['warnings']??[] as $w): ?><p><?php echo esc_html($w); ?></p><?php endforeach; endif; ?>
    <?php if($review&&$stage_token): ?>
    <div style="padding:24px;background:white;border:1px solid #ccd0d4;margin-top:24px">
    <p style="margin-top:0"><strong>STEP 2 OF 2 — REVIEW &amp; APPLY</strong></p>
    <h2><?php echo esc_html($review['title']); ?></h2>
    <p>ID: <?php echo esc_html($review['package_id']); ?> · <?php echo (int)$review['images']; ?> images · <?php echo $review['has_opp']?'OPP JSON included':'No OPP JSON'; ?></p>
    <?php if($review['rights']): ?><p>Rights note: <?php echo esc_html($review['rights']); ?></p><?php endif; ?>
    <?php if(!empty($review['target'])): ?><p><strong>Existing article:</strong> <?php echo esc_html($review['current_title']??''); ?> (<?php echo esc_html($review['status']??''); ?>). <a href="<?php echo esc_url(get_edit_post_link($review['target'],'raw')); ?>">Open current article</a> · <a href="<?php echo esc_url(kap_history_link($review['target'])); ?>">Export current/history</a></p><?php endif; ?>
    <?php if($review['kind']==='replace'): ?>
    <p><strong>New version detected.</strong> Update the existing article with the uploaded content, or create a separate draft. The previous text, metadata and stored OPP record are archived privately before an update.</p>
    <p><?php echo $review['status']==='publish'?'<strong>The update will go live immediately.</strong>':'The existing publication status will be preserved.'; ?> Close other editor tabs before updating. Existing images are retained, not copied into the JSON archive.</p>
    <?php if(!empty($review['missing_opp'])): ?><div class="notice notice-warning inline"><p>No new OPP JSON was supplied. The previous record will be archived, and the current record will be empty after updating.</p></div><?php endif; ?>
    <?php elseif($review['kind']==='existing'): ?><p><strong>This version is already imported.</strong> Open the existing article or make a separate draft.</p>
    <?php elseif($review['kind']==='new'): ?><p><strong>New article.</strong> Create a draft for review in WordPress. Nothing will be published automatically.</p>
    <?php elseif($review['kind']==='resume'): ?><p><strong>Unfinished draft import.</strong> Resume the same package if the draft has not been edited.</p>
    <?php else: ?><p><strong>Existing article cannot be updated.</strong> <?php echo esc_html($review['reason']??''); ?></p><?php endif; ?>
    <form method="post">
    <?php wp_nonce_field('kap_upload'); ?><input type="hidden" name="kap_stage" value="<?php echo esc_attr($stage_token); ?>">
    <?php if($review['kind']==='replace'): ?>
      <p><label><input type="checkbox" name="kap_confirm" value="yes"> Archive the current version and update the existing article.</label></p>
      <p><button class="button button-primary" name="kap_action" value="replace">Update existing article</button> <button class="button" name="kap_action" value="copy">Create separate draft</button></p>
    <?php elseif(in_array($review['kind'],['new','resume'],true)): ?>
      <p><button class="button button-primary" name="kap_action" value="import"><?php echo $review['kind']==='resume'?'Resume draft import':'Create draft'; ?></button><?php if($review['kind']==='resume'): ?> <button class="button" name="kap_action" value="copy">Create separate draft</button><?php endif; ?></p>
    <?php else: ?>
      <p><?php if($review['kind']==='existing'): ?><a class="button button-primary" href="<?php echo esc_url(get_edit_post_link($review['target'],'raw')); ?>">Open existing article</a> <?php endif; ?><button class="button" name="kap_action" value="copy">Create separate draft</button></p>
    <?php endif; ?>
    <p><button class="button" name="kap_action" value="recheck">Check current state again</button> <button class="button" name="kap_action" value="cancel">Discard upload / choose another</button></p>
    </form>
    <p class="description">Files are retained privately for up to 30 minutes in this login session. No need to upload again. Expiry: <?php echo esc_html(wp_date('H:i',$expires)); ?> (site time). A check alone never creates or modifies posts.</p></div>
    <?php else: ?>
    <form method="post" enctype="multipart/form-data" style="padding:24px;background:white;border:1px solid #ccd0d4;margin-top:24px">
    <p style="margin-top:0"><strong>STEP 1 OF 2 — UPLOAD</strong></p>
    <?php wp_nonce_field('kap_upload'); ?><p><label for="kap_zip"><strong>Article ZIP</strong></label></p><p><input type="file" name="kap_zip" id="kap_zip" accept=".zip,application/zip" required></p>
    <p><label for="kap_opp">Optional OPP JSON (experimental; private, max 128 KiB)</label><br><input type="file" name="kap_opp" id="kap_opp" accept=".json,application/json"></p>
    <p>Maximum package size: 20 MiB (or your hosting upload limit, whichever is smaller). Media URLs may be public after import, before publication.</p>
    <p><button class="button button-primary" name="kap_action" value="review">Upload &amp; review</button></p>
    <p class="description">Checks the package and detects existing articles. You decide what to do next. No article or media changes at this step.</p></form>
    <?php endif; ?>
    <details style="margin-top:20px"><summary>Interrupted import?</summary><p>Only when no import is running, select the same ZIP and clear a lock older than 30 minutes. Existing posts and media are not deleted.</p><form method="post" enctype="multipart/form-data"><?php wp_nonce_field('kap_upload'); ?><p><input type="file" name="kap_zip" accept=".zip,application/zip" required> <button class="button" name="kap_action" value="unlock">Clear stale lock</button></p></form></details></div>
    <?php
}
