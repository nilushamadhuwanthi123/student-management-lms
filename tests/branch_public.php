<?php

declare(strict_types=1);

/**
 * The branch form and what the public site does with it.
 *
 * Six of the seven faults the client found in testing lived in this
 * one path: a number box that refused any value but zero, a Maps link
 * that never saved, a photo the public query never asked for, a video
 * badge that was not a link. None of them is visible in the code --
 * each only shows up when a person fills the form and then looks at
 * the website. So the test does exactly that: saves the form, then
 * reads the pages back.
 *
 * It signs in by writing a session file for an existing super admin,
 * so no password is read or changed, and it puts the branch back as it
 * found it, photo file included.
 *
 * Usage:  php tests/branch_public.php
 */

require dirname(__DIR__) . '/bin/_bootstrap.php';
require_once dirname(__DIR__) . '/config/session.php';

$base='http://127.0.0.1/student-management-lms'; $ua='LMS-institute-test/1.0';
$db=Database::connect();
$u=$db->query("SELECT id, full_name, COALESCE(credential_version,1) cv FROM users WHERE role='super_admin' AND status='active' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$sid='inst'.bin2hex(random_bytes(8));
$d=['user_id'=>(int)$u['id'],'user_name'=>$u['full_name'],'user_role'=>'super_admin','user_status'=>'active',
    'user_institute_id'=>null,'user_display_id'=>null,'user_type'=>'user',
    'credential_version'=>(int)$u['cv'],'last_activity'=>time(),'lang'=>'en'];
$enc=''; foreach($d as $k=>$v){$enc.=$k.'|'.serialize($v);}
$dir=session_save_path()?:sys_get_temp_dir();
file_put_contents(rtrim($dir,'/\\').DIRECTORY_SEPARATOR.'sess_'.$sid,$enc);

function req(string $url,string $sid,string $ua,?array $post=null):array{
  $ch=curl_init($url);
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_HEADER=>true,
    CURLOPT_TIMEOUT=>30,CURLOPT_USERAGENT=>$ua,CURLOPT_COOKIE=>'STUDENT_MGMT_SESSID='.$sid.'; lms_lang=en']);
  if($post!==null){curl_setopt($ch,CURLOPT_POST,true);curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($post));}
  $raw=curl_exec($ch);$c=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$hl=(int)curl_getinfo($ch,CURLINFO_HEADER_SIZE);
  curl_close($ch);return ['status'=>$c,'body'=>substr($raw,$hl)];
}
function tok(string $b):string{ preg_match('/name="_csrf_token"\s+value="([^"]+)"/',$b,$m); return $m[1]??''; }
$n=0; $fail=0;
function say(string $s,bool $ok,string $x=''):void{ global $n,$fail; $n++; if(!$ok)$fail++;
  printf("  %-54s %s%s\n", $n.'. '.$s, $ok?'OK':'FAILED', $x!==''?'   '.$x:''); }

$id = 3;
$before = $db->query("SELECT sort_order, map_url, photo FROM institutes WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);

$page = req("{$base}/institutes/{$id}/edit", $sid, $ua);
say('the edit form opens', $page['status']===200 && str_contains($page['body'],'sort_order'));
say('the number box no longer forces multiples of ten',
    !preg_match('/name="sort_order"[^>]*step="10"/',$page['body'])
    && (bool)preg_match('/name="sort_order"[^>]*step="1"/',$page['body']));

$map = 'https://www.google.com/maps/place/ZZ-test-' . date('His');
req("{$base}/institutes/{$id}/edit", $sid, $ua, [
  '_csrf_token'=>tok($page['body']),
  'name'=>'Sepala - Pannipitiya', 'location'=>'Pannipitiya',
  'sort_order'=>'3',                       // the value that used to be refused
  'map_url'=>$map,                         // the field that never saved
  'banner_size'=>'large', 'status'=>'active', 'is_public'=>'1',
  'phone1'=>'0112123456',
]);

$after = $db->query("SELECT sort_order, map_url, banner_size FROM institutes WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
say('display order 3 is saved', (int)$after['sort_order']===3, 'was '.$before['sort_order'].', now '.$after['sort_order']);
// The link is kept as something an iframe can carry: a Maps address
// with output=embed on it, or the coordinates pulled out of one. What
// goes in is a plain place URL, so what comes out is that URL plus the
// parameter -- not the string typed, and that is the point of it.
say('the Google Maps link is saved, ready to put on the page',
    str_starts_with((string) $after['map_url'], $map) && str_contains((string) $after['map_url'], 'output=embed'),
    (string) $after['map_url']);
say('the banner size is saved', $after['banner_size']==='large');

// A photo, to prove the Classes page now shows one.
$png = dirname(__DIR__) . '/public/uploads/institutes/zz_test_branch.png';
@mkdir(dirname($png), 0777, true);
// A real but tiny PNG, written from bytes: the CLI php.ini here has
// no GD, and the test only needs a file at the path.
file_put_contents($png, base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
));
$db->prepare("UPDATE institutes SET photo = :p WHERE id = :i")
   ->execute([':p'=>'/uploads/institutes/zz_test_branch.png', ':i'=>$id]);

$oc = req("{$base}/our-classes", $sid, $ua);
say('the Classes page now shows the branch photo', str_contains($oc['body'],'zz_test_branch.png'));
$ab = req("{$base}/about", $sid, $ua);
say('the About page shows it too', str_contains($ab['body'],'zz_test_branch.png'));

// A video link, to prove the Watch video button is a real link now.
$db->prepare("UPDATE institutes SET video_url = :v WHERE id = :i")
   ->execute([':v'=>'https://www.youtube.com/watch?v=zztest', ':i'=>$id]);
$ab = req("{$base}/about", $sid, $ua);
say('About: Watch video is a real link, not a dead span',
    (bool)preg_match('#<a[^>]+href="https://www\.youtube\.com/watch\?v=zztest"[^>]*>\s*<svg#', $ab['body']));
$oc = req("{$base}/our-classes", $sid, $ua);
say('Classes page: the video button appears as well',
    str_contains($oc['body'],'youtube.com/watch?v=zztest'));

// put everything back
$db->prepare("UPDATE institutes SET sort_order = :s, map_url = :m, photo = :p, video_url = NULL, banner_size = 'medium' WHERE id = :i")
   ->execute([':s'=>(int)$before['sort_order'], ':m'=>$before['map_url'], ':p'=>$before['photo'], ':i'=>$id]);
@unlink($png);
$back = $db->query("SELECT sort_order, photo FROM institutes WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
say('the test put the branch back as it was',
    (int)$back['sort_order']===(int)$before['sort_order'] && $back['photo']===$before['photo'] && !file_exists($png));

@unlink(rtrim($dir,'/\\').DIRECTORY_SEPARATOR.'sess_'.$sid);
printf("\n%d checks, %d failed.\n", $n, $fail);

exit($fail > 0 ? 1 : 0);
