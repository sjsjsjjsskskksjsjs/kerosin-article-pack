<?php
/** KEROSIN Article Pack: data-only format and validation. GPL-2.0-or-later. */
if (!defined('ABSPATH') && PHP_SAPI !== 'cli') { exit; }
const KAP_MAX_ZIP = 20 * 1024 * 1024;
const KAP_MAX_TOTAL = 40 * 1024 * 1024;
const KAP_MAX_IMAGE = 8 * 1024 * 1024;
const KAP_MAX_PIXELS = 12000000;
const KAP_MAX_ASSETS = 40;
function kap_fail($message) { throw new RuntimeException($message); }
function kap_list($x) { return is_array($x) && ($x === [] || array_keys($x) === range(0, count($x)-1)); }
function kap_keys($x, $required, $optional, $where) {
    if (!is_array($x)) kap_fail("Expected object: $where");
    foreach ($required as $k) if (!array_key_exists($k, $x)) kap_fail("Missing $where.$k");
    foreach (array_keys($x) as $k) if (!in_array($k, array_merge($required,$optional),true)) kap_fail("Unknown field: $where.$k");
}
function kap_string($x,$max,$where,$empty=false) {
    if (!is_string($x) || strlen($x)>$max || (!$empty && trim($x)==='') || !preg_match('//u',$x) || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$x)) kap_fail("Invalid text: $where");
}
function kap_json($raw,$where) {
    if (!is_string($raw) || strlen($raw)>131072 || substr(ltrim($raw),0,1)!=='{') kap_fail("Invalid JSON size: $where");
    try { $x=json_decode($raw,true,32,JSON_THROW_ON_ERROR); } catch (Throwable $e) { kap_fail("Invalid JSON: $where"); }
    if (!is_array($x)) kap_fail("Expected JSON object: $where");
    return $x;
}
function kap_asset_path($p) { return is_string($p) && preg_match('~\Aassets/[a-z0-9][a-z0-9_-]{0,100}\.(?:jpg|jpeg|png|webp)\z~D',$p); }
function kap_slug($x) { return is_string($x) && strlen($x)<=100 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D',$x); }
function kap_manifest($raw) {
    $m=kap_json($raw,'manifest.json');
    kap_keys($m,['format','version','id','title','slug','assets'],['excerpt','categories','tags','cover','sources','rights'],'manifest');
    foreach ($m as $k=>$v) if ($v===null) kap_fail("Invalid null manifest.$k");
    if ($m['format']!=='kerosin.article-pack' || $m['version']!==1) kap_fail('Unsupported format/version');
    if (!kap_slug($m['id']) || !kap_slug($m['slug'])) kap_fail('Invalid id or slug');
    kap_string($m['title'],400,'title');
    kap_string($m['excerpt']??'',3000,'excerpt',true);
    kap_string($m['rights']??'',2000,'rights',true);
    foreach (['categories','tags'] as $k) {
        $v=$m[$k]??[];
        if (!kap_list($v)||count($v)>30) kap_fail("Invalid $k list");
        foreach ($v as $s) kap_string($s,180,$k);
    }
    $sources=$m['sources']??[];
    if (!kap_list($sources)||count($sources)>40) kap_fail('Invalid sources list');
    foreach ($sources as $s) {
        kap_keys($s,['title','url'],[],'source'); kap_string($s['title'],300,'source.title'); kap_string($s['url'],2000,'source.url');
        if (!filter_var($s['url'],FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($s['url'],PHP_URL_SCHEME)),['https','http'],true)) kap_fail('Invalid source URL');
    }
    if (!kap_list($m['assets'])||count($m['assets'])>KAP_MAX_ASSETS) kap_fail('Invalid assets list');
    $paths=[];
    foreach ($m['assets'] as $a) {
        kap_keys($a,['path','sha256','alt'],['caption','credit'],'asset');
        foreach ($a as $k=>$v) if ($v===null) kap_fail("Invalid null asset.$k");
        if (!kap_asset_path($a['path'])||isset($paths[$a['path']])) kap_fail('Invalid or duplicate asset path');
        if (!is_string($a['sha256'])||!preg_match('/\A[0-9a-f]{64}\z/D',$a['sha256'])) kap_fail('Invalid asset SHA-256');
        kap_string($a['alt'],1000,'alt',true); kap_string($a['caption']??'',2000,'caption',true); kap_string($a['credit']??'',1000,'credit',true);
        $paths[$a['path']]=$a;
    }
    if (isset($m['cover']) && (!is_string($m['cover'])||!isset($paths[$m['cover']]))) kap_fail('Cover must be a declared image');
    return $m;
}
function kap_style($raw) {
    if ($raw===null) return [];
    $s=kap_json($raw,'style.json');
    kap_keys($s,[],['font','heading_font','code_font','max_width_px','font_size_px','line_height','accent','heading_color','text_color','code_background','code_color'],'style');
    foreach (['font','heading_font','code_font'] as $k) if (isset($s[$k])&&!in_array($s[$k],['inherit','system','serif','mono'],true)) kap_fail("Invalid style.$k");
    foreach (['max_width_px'=>[480,1200],'font_size_px'=>[14,24]] as $k=>$range) if (isset($s[$k])&&(!is_int($s[$k])||$s[$k]<$range[0]||$s[$k]>$range[1])) kap_fail("Invalid style.$k");
    if (isset($s['line_height']) && ((!is_int($s['line_height'])&&!is_float($s['line_height'])) || $s['line_height']<1.3 || $s['line_height']>2.0)) kap_fail('Invalid style.line_height');
    foreach (['accent','heading_color','text_color','code_background','code_color'] as $k) if (isset($s[$k])&&(!is_string($s[$k])||!preg_match('/\A#[0-9a-fA-F]{6}\z/D',$s[$k]))) kap_fail("Invalid style.$k");
    // Null must not bypass optional field validation.
    foreach ($s as $k=>$v) if ($v===null) kap_fail("Invalid null style.$k");
    return $s;
}
function kap_image_info($raw,$a) {
    $p=$a['path'];
    if (!is_string($raw)||strlen($raw)>KAP_MAX_IMAGE||!hash_equals($a['sha256'],hash('sha256',$raw))) kap_fail("Size or SHA-256 mismatch: $p");
    $info=@getimagesizefromstring($raw);
    $ext=strtolower(pathinfo($p,PATHINFO_EXTENSION));
    $mime=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'][$ext];
    if (!$info || ($info['mime']??'')!==$mime || $info[0]<1 || $info[1]<1 || $info[0]>8192 || $info[1]>8192 || $info[0]*$info[1]>KAP_MAX_PIXELS) kap_fail("Invalid image dimensions or type: $p");
    return ['width'=>$info[0],'height'=>$info[1],'mime'=>$mime];
}
function kap_open_package($file) {
    if (!class_exists('ZipArchive')) kap_fail('PHP ZipArchive extension is required');
    if (!is_file($file)||filesize($file)>KAP_MAX_ZIP) kap_fail('ZIP exceeds 20 MiB or is missing');
    $z=new ZipArchive();
    if ($z->open($file,ZipArchive::RDONLY)!==true) kap_fail('Cannot open ZIP');
    try {
        if ($z->numFiles>KAP_MAX_ASSETS+4) kap_fail('Too many ZIP members');
        $entries=[];$total=0;
        for($i=0;$i<$z->numFiles;$i++){
            $st=$z->statIndex($i); if (!$st) kap_fail('Cannot read ZIP metadata');
            $p=$st['name'];
            if ($p==='assets/' && $st['size']===0) { if(isset($entries[$p]))kap_fail('Duplicate ZIP member'); $entries[$p]=$st;continue; }
            if (!in_array($p,['manifest.json','article.html','style.json'],true)&&!kap_asset_path($p)) kap_fail('Unexpected ZIP member: '.$p);
            if(isset($entries[$p]))kap_fail('Duplicate ZIP member: '.$p);
            $os=0;$attr=0;
            if($z->getExternalAttributesIndex($i,$os,$attr) && $os===3 && (($attr>>16)&0170000)!==0 && (($attr>>16)&0170000)!==0100000)kap_fail('Nonregular ZIP member');
            if (($st['encryption_method']??0)!==0)kap_fail('Encrypted ZIP members not supported');
            $limit=kap_asset_path($p)?KAP_MAX_IMAGE:($p==='article.html'?1048576:131072);
            if ($st['size']<1||$st['size']>$limit)kap_fail('ZIP member size invalid: '.$p);
            $total+=$st['size'];if($total>KAP_MAX_TOTAL)kap_fail('ZIP uncompressed size exceeds 40 MiB');
            $entries[$p]=$st;
        }
        $read=function($p)use($z,$entries){if(!isset($entries[$p]))kap_fail('Missing ZIP member: '.$p);$st=$entries[$p];$raw=$z->getFromIndex($st['index'],$st['size']);if(!is_string($raw)||strlen($raw)!==$st['size'])kap_fail('Cannot read ZIP member: '.$p);return $raw;};
        $m=kap_manifest($read('manifest.json'));$html=$read('article.html');kap_string($html,1048576,'article.html');
        $style=kap_style(isset($entries['style.json'])?$read('style.json'):null);
        $declared=['manifest.json'=>true,'article.html'=>true,'assets/'=>true];if(isset($entries['style.json']))$declared['style.json']=true;
        $info=[];foreach($m['assets'] as $a){$p=$a['path'];$declared[$p]=true;$info[$p]=kap_image_info($read($p),$a);}
        foreach($entries as $p=>$st)if(!isset($declared[$p]))kap_fail('Undeclared ZIP member: '.$p);
        // Fingerprint exact logical content, independent of ZIP order or timestamps.
        $fingerprint=hash('sha256',json_encode([$m,$style,hash('sha256',$html)],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        return ['zip'=>$z,'read'=>$read,'manifest'=>$m,'html'=>$html,'style'=>$style,'images'=>$info,'fingerprint'=>$fingerprint];
    } catch(Throwable $e){$z->close();throw $e;}
}
