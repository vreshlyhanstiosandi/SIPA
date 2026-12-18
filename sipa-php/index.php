<?php
session_start();
require_once __DIR__.'/config/database.php';
require_once __DIR__.'/includes/functions.php';
$page = $_GET['page'] ?? (isset($_SESSION['user']) ? 'dashboard' : 'login');
$user = $_SESSION['user'] ?? null;
$SLOTS = ['09:00 - 09:15','09:15 - 09:30','09:30 - 09:45','09:45 - 10:00','10:00 - 10:15','10:15 - 10:30','10:30 - 10:45','10:45 - 11:00','13:00 - 13:15','13:15 - 13:30','13:30 - 13:45','13:45 - 14:00']; // kuota 5/15menit
if (($_GET['api'] ?? '') === 'quota') {   // JSON kuota per jam, dipakai halaman Ambil Antrian
  header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
  if (!$user) { http_response_code(401); echo '{"error":"login"}'; exit; }
  $sid = (int)($_GET['service_id'] ?? 0); $d = $_GET['date'] ?? '';
  if (!$sid || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) { http_response_code(422); echo '{"error":"input"}'; exit; }
  $st = $pdo->prepare("SELECT quota FROM services WHERE id=? AND status='aktif'"); $st->execute([$sid]); $quota = $st->fetchColumn();
  if ($quota === false) { http_response_code(404); echo '{"error":"layanan"}'; exit; }
  $st = $pdo->prepare("SELECT slot, COUNT(*) c FROM queues WHERE service_id=? AND visit_date=? AND status<>'batal' GROUP BY slot"); $st->execute([$sid, $d]);
  $taken = []; foreach ($st->fetchAll() as $r) { $taken[$r['slot']] = (int)$r['c']; }
  echo json_encode(['total' => (int)$quota, 'taken' => (object)$taken]); exit;
}
$public = ['login','register'];
if (!in_array($page, $public, true) && !$user) redirect('login');
if ($user && in_array($page, $public, true)) redirect('dashboard');
if ($user && $user['role']==='admin' && $page==='dashboard') redirect('services');   // admin: halaman awal = Kelola Layanan
$allowed = ['pemohon'=>['dashboard','ambil','riwayat','bantuan'], 'petugas'=>['dashboard','antrian','panggil','bantuan'], 'admin'=>['services','pemohon','pegawai','antrian']];
if ($user && !in_array($page, $allowed[$user['role']] ?? [], true)) { http_response_code(403); $page='forbidden'; }
$error=''; $success='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
  verify_csrf(); $action=$_POST['action'] ?? '';
  try {
    if ($action==='register') {
      $name=trim($_POST['name']??''); $email=strtolower(trim($_POST['email']??'')); $username=trim($_POST['username']??''); $password=$_POST['password']??'';
      if ($name==='') $name=$username;
      if (!$name || !filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)<8 || !$username) throw new RuntimeException('Lengkapi data dengan benar. Password minimal 8 karakter.');
      $st=$pdo->prepare('INSERT INTO users(name,email,username,password_hash,role,status) VALUES(?,?,?,?,\'pemohon\',\'aktif\')'); $st->execute([$name,$email,$username,password_hash($password,PASSWORD_DEFAULT)]);
      flash('success','Pendaftaran berhasil. Silakan masuk.'); redirect('login');
    }
    if ($action==='login') {
      $login=trim($_POST['login']??''); $st=$pdo->prepare('SELECT id,name,email,username,password_hash,role,status FROM users WHERE username=? OR email=? LIMIT 1'); $st->execute([$login,$login]); $u=$st->fetch();
      if (!$u || !password_verify($_POST['password']??'', $u['password_hash']) || $u['status']!=='aktif') throw new RuntimeException('Username/email atau password salah, atau akun tidak aktif.');
      session_regenerate_id(true); unset($u['password_hash']); $_SESSION['user']=$u; redirect('dashboard');
    }
    require_login();
    if ($action==='logout') { $_SESSION=[]; session_destroy(); header('Location: index.php?page=login'); exit; }
    if ($action==='queue') {
      if ($user['role']!=='pemohon') throw new RuntimeException('Hanya pemohon yang dapat mengambil antrian.');
      $service=(int)($_POST['service_id']??0); $date=$_POST['visit_date']??''; $slot=$_POST['slot']??'';
      if (!$service || !$date || !$slot || $date < date('Y-m-d')) throw new RuntimeException('Pilih layanan, tanggal hari ini atau setelahnya, dan jam kunjungan.');
      if (!in_array($slot,$SLOTS,true)) throw new RuntimeException('Jam kunjungan tidak valid.');
      if ($date===date('Y-m-d') && preg_match('/-\s*(\d{2}):(\d{2})\s*$/',$slot,$m) && ((int)$m[1]*60+(int)$m[2]) <= ((int)date('G')*60+(int)date('i'))) throw new RuntimeException('Jam kunjungan ini sudah lewat. Pilih jam yang lain.');
      $pdo->beginTransaction();
      $st=$pdo->prepare('SELECT id,name,quota FROM services WHERE id=? AND status=\'aktif\' FOR UPDATE'); $st->execute([$service]); $svc=$st->fetch(); if (!$svc) throw new RuntimeException('Layanan tidak tersedia.');
            $st=$pdo->prepare('SELECT COUNT(*) FROM queues WHERE service_id=? AND visit_date=? AND slot=? AND status<>\'batal\''); $chosen=null;
      foreach (array_slice($SLOTS, array_search($slot,$SLOTS,true)) as $s) {
        $st->execute([$service,$date,$s]);
        if ((int)$st->fetchColumn() < (int)$svc['quota']) { $chosen=$s; break; }
      }
      if ($chosen===null) throw new RuntimeException('Kuota mulai jam tersebut sudah penuh. Pilih tanggal lain.');
      $moved = $chosen!==$slot; $slot=$chosen;
      $st=$pdo->prepare('SELECT COALESCE(MAX(queue_number),0)+1 FROM queues WHERE service_id=? AND visit_date=?'); $st->execute([$service,$date]); $number=(int)$st->fetchColumn();
      $st=$pdo->prepare('INSERT INTO queues(user_id,service_id,visit_date,slot,queue_number,status) VALUES(?,?,?,?,?,\'menunggu\')'); $st->execute([$user['id'],$service,$date,$slot,$number]); $pdo->commit(); flash('success','Antrian berhasil dibuat: '.$svc['name'].' nomor '.sprintf('A-%03d',$number).', jam '.jam_id($slot).($moved?' (dipindahkan karena jam pilihan Anda penuh)':'')); redirect('riwayat');
    }
    if ($action==='service_save' && $user['role']==='admin') {
      $id=(int)($_POST['id']??0); $name=trim($_POST['name']??''); $desc=trim($_POST['description']??''); $quota=max(1,(int)($_POST['quota']??50)); $status=($_POST['status']??'aktif')==='aktif'?'aktif':'nonaktif'; if (!$name) throw new RuntimeException('Nama layanan wajib diisi.');
      if ($id) { $st=$pdo->prepare('UPDATE services SET name=?,description=?,quota=?,status=? WHERE id=?'); $st->execute([$name,$desc,$quota,$status,$id]); } else { $st=$pdo->prepare('INSERT INTO services(name,description,quota,status) VALUES(?,?,?,?)'); $st->execute([$name,$desc,$quota,$status]); } flash('success','Data layanan disimpan.'); redirect('services');
    }
    if ($action==='service_delete' && $user['role']==='admin') { $st=$pdo->prepare('UPDATE services SET status=\'nonaktif\' WHERE id=?'); $st->execute([(int)$_POST['id']]); flash('success','Layanan dinonaktifkan.'); redirect('services'); }
    if ($action==='user_save' && $user['role']==='admin') {
      $id=(int)($_POST['id']??0); $name=trim($_POST['name']??''); $email=strtolower(trim($_POST['email']??'')); $username=trim($_POST['username']??''); $role=$_POST['role']??'pemohon'; $status=($_POST['status']??'aktif')==='aktif'?'aktif':'nonaktif'; $password=$_POST['password']??'';
      if (!$name || !filter_var($email,FILTER_VALIDATE_EMAIL) || !$username || !in_array($role,['pemohon','petugas','admin'],true)) throw new RuntimeException('Periksa kembali data akun.');
      if ($id) { if ($password!=='') { if(strlen($password)<8) throw new RuntimeException('Password minimal 8 karakter.'); $st=$pdo->prepare('UPDATE users SET name=?,email=?,username=?,role=?,status=?,password_hash=? WHERE id=?'); $st->execute([$name,$email,$username,$role,$status,password_hash($password,PASSWORD_DEFAULT),$id]); } else { $st=$pdo->prepare('UPDATE users SET name=?,email=?,username=?,role=?,status=? WHERE id=?'); $st->execute([$name,$email,$username,$role,$status,$id]); } }
      else { if(strlen($password)<8) throw new RuntimeException('Password minimal 8 karakter.'); $st=$pdo->prepare('INSERT INTO users(name,email,username,password_hash,role,status) VALUES(?,?,?,?,?,?)'); $st->execute([$name,$email,$username,password_hash($password,PASSWORD_DEFAULT),$role,$status]); }
      flash('success','Data akun disimpan.'); redirect(in_array($_POST['back']??'',['pemohon','pegawai'],true)?$_POST['back']:'pegawai');
    }
    if ($action==='user_delete' && $user['role']==='admin') { $id=(int)$_POST['id']; if ($id===(int)$user['id']) throw new RuntimeException('Akun yang sedang digunakan tidak dapat dinonaktifkan.'); $st=$pdo->prepare('UPDATE users SET status=\'nonaktif\' WHERE id=?'); $st->execute([$id]); flash('success','Akun dinonaktifkan.'); redirect(in_array($_POST['back']??'',['pemohon','pegawai'],true)?$_POST['back']:'pegawai'); }
    if ($action==='queue_skip' && $user['role']==='petugas') { $st=$pdo->prepare('UPDATE queues SET handled_by=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND status=\'menunggu\''); $st->execute([$user['id'],(int)($_POST['id']??0)]); flash('success','Antrian dilewati.'); redirect('panggil'); }
    if ($action==='queue_status' && in_array($user['role'],['petugas','admin'],true)) { $status=$_POST['status']??''; if(!in_array($status,['dipanggil','dilayani','selesai','batal'],true)) throw new RuntimeException('Status tidak valid.'); $st=$pdo->prepare('UPDATE queues SET status=?,handled_by=? WHERE id=?'); $st->execute([$status,$user['id'],(int)$_POST['id']]); flash('success','Status antrian diperbarui.'); redirect(in_array($_POST['back']??'',['antrian','panggil'],true)?$_POST['back']:'antrian'); }
  } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); $error=$e instanceof PDOException ? (str_contains($e->getMessage(),'Duplicate')?'Username atau email sudah digunakan.':'Terjadi kesalahan database. Periksa konfigurasi dan data.') : $e->getMessage(); }
}
$success=$_SESSION['flash_success']??''; unset($_SESSION['flash_success']);
function h($v){return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8');}
function status_badge($s){return '<span class="badge '.h($s).'">'.h(ucfirst($s)).'</span>';}
function page_title($p){$m=['dashboard'=>'Dashboard','ambil'=>'Ambil Antrian','riwayat'=>'Riwayat Antrian','bantuan'=>'Bantuan','services'=>'Kelola Layanan','pemohon'=>'Kelola Pemohon','pegawai'=>'Kelola Pegawai','antrian'=>'Daftar dan Riwayat','panggil'=>'Panggil Antrian','login'=>'Masuk','register'=>'Daftar','forbidden'=>'Akses Ditolak'];return $m[$p]??'SIPA';}
$stats=[]; $rows=[];
if ($user && $page==='dashboard') {
 if($user['role']==='pemohon'){$st=$pdo->prepare("SELECT q.*,s.name service_name FROM queues q JOIN services s ON s.id=q.service_id WHERE q.user_id=? AND q.status IN ('menunggu','dipanggil','dilayani') AND q.visit_date>=CURDATE() ORDER BY q.visit_date,q.slot,q.id LIMIT 1");$st->execute([$user['id']]);$latest=$st->fetch();}
 else {$stats['total']=(int)$pdo->query('SELECT COUNT(*) FROM queues WHERE visit_date=CURDATE()')->fetchColumn();$stats['waiting']=(int)$pdo->query("SELECT COUNT(*) FROM queues WHERE visit_date=CURDATE() AND status='menunggu'")->fetchColumn();$stats['serving']=(int)$pdo->query("SELECT COUNT(*) FROM queues WHERE visit_date=CURDATE() AND status='dilayani'")->fetchColumn();$stats['done']=(int)$pdo->query("SELECT COUNT(*) FROM queues WHERE visit_date=CURDATE() AND status='selesai'")->fetchColumn();}
}
if($user && $page==='ambil'){$rows=$pdo->query("SELECT id,name,quota FROM services WHERE status='aktif' ORDER BY name")->fetchAll();}
if($user && $page==='riwayat'){$st=$pdo->prepare('SELECT q.*,s.name service_name FROM queues q JOIN services s ON s.id=q.service_id WHERE q.user_id=? ORDER BY q.created_at DESC');$st->execute([$user['id']]);$rows=$st->fetchAll();}
if($user && $page==='services'){$rows=$pdo->query('SELECT * FROM services ORDER BY id DESC')->fetchAll();}
if($user && in_array($page,['pemohon','pegawai'],true)){$where=$page==='pemohon'?"role='pemohon'":"role IN ('petugas','admin')";$rows=$pdo->query("SELECT id,name,email,username,role,status,created_at FROM users WHERE $where ORDER BY id DESC")->fetchAll();}
if($user && $page==='antrian'){$rows=$pdo->query('SELECT q.*,u.name applicant,s.name service_name FROM queues q JOIN users u ON u.id=q.user_id JOIN services s ON s.id=q.service_id ORDER BY q.visit_date DESC,q.slot,q.queue_number')->fetchAll();}
$next=null; $after=null; $serving=[];
if($user && $page==='panggil'){
 $base="SELECT q.*,u.name applicant,s.name service_name FROM queues q JOIN users u ON u.id=q.user_id JOIN services s ON s.id=q.service_id";
 $waiting=$pdo->query("$base WHERE q.visit_date>=CURDATE() AND q.status='menunggu' ORDER BY q.visit_date, q.handled_by IS NOT NULL, IF(q.handled_by IS NULL,NULL,q.updated_at), q.slot, q.queue_number LIMIT 2")->fetchAll();
 $next=$waiting[0]??null; $after=$waiting[1]??null;
 $serving=$pdo->query("$base WHERE q.visit_date=CURDATE() AND q.status IN ('dipanggil','dilayani') ORDER BY q.slot,q.queue_number")->fetchAll();
}
$edit=null; if($user && $user['role']==='admin' && isset($_GET['edit'])) {if($page==='services'){$st=$pdo->prepare('SELECT * FROM services WHERE id=?');$st->execute([(int)$_GET['edit']]);$edit=$st->fetch();}if(in_array($page,['pemohon','pegawai'],true)){$st=$pdo->prepare('SELECT id,name,email,username,role,status FROM users WHERE id=?');$st->execute([(int)$_GET['edit']]);$edit=$st->fetch();}}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=h(page_title($page))?> | SIPA</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap">
<link rel="stylesheet" href="assets/style.css">
</head>
<body>
<?php if (in_array($page, ['login','register'], true)): $isLogin = $page==='login'; ?>
<main class="auth">
  <form class="auth-box <?=$isLogin?'login':'register'?>" method="post" novalidate>
    <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
    <input type="hidden" name="action" value="<?=$isLogin?'login':'register'?>">
    <h1><?=$isLogin?'MASUK':'DAFTAR'?></h1>
    <?php if($error):?><div class="alert error" role="alert"><?=h($error)?></div><?php endif;?>
    <?php if($success):?><div class="alert success" role="status"><?=h($success)?></div><?php endif;?>
    <?php if(!$isLogin):?>
    <div class="fld"><label for="email">Email</label><input class="inp" id="email" name="email" type="email" required autocomplete="email" value="<?=h($_POST['email']??'')?>"></div>
    <?php endif;?>
    <div class="fld"><label for="u">Username</label><input class="inp" id="u" name="<?=$isLogin?'login':'username'?>" required autocomplete="username" value="<?=h($_POST[$isLogin?'login':'username']??'')?>"></div>
    <div class="fld"><label for="p">Password</label><input class="inp" id="p" name="password" type="password" required minlength="8" autocomplete="<?=$isLogin?'current-password':'new-password'?>"></div>
    <button class="btn-auth" type="submit"><?=$isLogin?'MASUK':'DAFTAR'?></button>
    <a class="auth-switch" href="index.php?page=<?=$isLogin?'register':'login'?>"><?=$isLogin?'belum punya akun? daftar':'punya akun? masuk'?></a>
  </form>
</main>
<?php else:
  $isAdmin = $user['role']==='admin';
  $menus = [
    'pemohon' => [['dashboard','Dashboard','home'],['ambil','Ambil Antrian','ambil'],['riwayat','Riwayat Antrian','riwayat'],['bantuan','Bantuan','bantuan']],
    'petugas' => [['dashboard','Dashboard','home'],['antrian','Daftar dan Riwayat','daftar'],['panggil','Panggil Antrian','panggil'],['bantuan','Bantuan','bantuan']],
    'admin'   => [['services','Kelola Layanan','layanan'],['pemohon','Kelola Pemohon','kelola'],['pegawai','Kelola Pegawai','kelola']],
  ];
?>
<div class="shell">
  <aside class="sidebar" id="sidebar">
    <a class="brand" href="index.php?page=<?=$isAdmin?'services':'dashboard'?>"><strong>SIPA</strong><span>SISTEM PELAYANAN ANTRIAN</span></a>
    <nav class="menu" aria-label="Menu utama">
      <?php foreach($menus[$user['role']] as [$key,$label,$ic]):?>
      <a href="index.php?page=<?=$key?>" class="<?=$page===$key?'active':''?>" <?=$page===$key?'aria-current="page"':''?>><?=icon($ic)?><span><?=h($label)?></span></a>
      <?php endforeach;?>
      <form method="post"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="logout"><button type="submit"><?=icon('keluar')?><span>Keluar</span></button></form>
    </nav>
  </aside>
  <div class="main">
    <header class="topbar">
      <button class="menu-toggle" id="menuToggle" type="button" aria-label="Buka menu" aria-expanded="false" aria-controls="sidebar">☰</button>
      <?php if($isAdmin):?><span class="welcome">Selamat Datang</span><?php endif;?>
      <div class="user"><span class="user-name"><?=h($user['name'])?></span><span class="avatar"><?=icon('user')?></span></div>
    </header>
    <main class="content <?=$isAdmin?'admin':''?>" <?=in_array($page,['dashboard','riwayat','antrian','panggil'],true)?'data-live="3000"':''?>>
      <?php if($error):?><div class="alert error" role="alert"><?=h($error)?></div><?php endif;?>
      <?php if($success):?><div class="alert success" role="status"><?=h($success)?></div><?php endif;?>

<?php /* ================= DASHBOARD PEMOHON ================= */ ?>
<?php if($page==='dashboard' && $user['role']==='pemohon'): $s = $latest ?? null; ?>
      <h1 class="page-title">Dashboard</h1>
      <section class="cards" aria-label="Ringkasan antrian">
        <article class="card">
          <h3>Nomor Antrian Anda</h3>
          <p class="big"><?=$s?h(nomor((int)$s['queue_number'])):'-'?></p>
          <p class="foot"><?php if($s):?>Waktu Kunjungan<br><?=h(tgl_label($s['visit_date']))?>, <?=h(jam_id($s['slot']))?><?php else:?>Belum ada antrian aktif.<br><a href="index.php?page=ambil">Ambil antrian</a><?php endif;?></p>
        </article>
        <article class="card"><h3>Status</h3><p class="big word"><?=$s?h($s['status']):'belum ada'?></p></article>
        <article class="card"><h3>Layanan</h3><p class="big mid"><?=$s?h($s['service_name']):'-'?></p></article>
      </section>
      <div class="note">catatan*<ul><li>siapkan 3 materai 10.000</li><li>faktur pembayaran WTO</li></ul></div>

<?php /* ================= DASHBOARD PETUGAS ================= */ ?>
<?php elseif($page==='dashboard'): ?>
      <h1 class="page-title">Dashboard Petugas</h1>
      <section class="cards" aria-label="Statistik hari ini">
        <article class="card stat"><h3>Antrian Hari Ini</h3><p class="big"><?=(int)($stats['total']??0)?></p><p class="sub">Total Antrian</p></article>
        <article class="card stat"><h3>Sedang Dilayani</h3><p class="big"><?=(int)($stats['serving']??0)?></p><p class="sub">Antrian</p></article>
        <article class="card stat"><h3>Selesai Hari Ini</h3><p class="big"><?=(int)($stats['done']??0)?></p><p class="sub">Antrian</p></article>
      </section>

<?php /* ================= AMBIL ANTRIAN ================= */ ?>
<?php elseif($page==='ambil' && $user['role']==='pemohon'): ?>
      <h1 class="page-title t-form">Ambil Antrian</h1>
      <form method="post" class="panel-form" id="formAmbil" data-endpoint="index.php?api=quota" novalidate>
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="queue">
        <div class="fld"><label for="service_id">Pilih Layanan</label>
          <select class="inp" id="service_id" name="service_id" required>
            <?php foreach($rows as $r):?><option value="<?=$r['id']?>">A - <?=h($r['name'])?></option><?php endforeach;?>
            <?php if(!$rows):?><option value="">Belum ada layanan aktif</option><?php endif;?>
          </select></div>
        <div class="fld"><label for="visit_date">Pilih Tanggal Kunjungan</label>
          <div class="datebox">
            <input class="inp" type="text" id="tglTampil" value="<?=h(tgl_id(date('Y-m-d')))?>" readonly tabindex="-1" aria-hidden="true">
            <input type="date" id="visit_date" name="visit_date" min="<?=date('Y-m-d')?>" value="<?=date('Y-m-d')?>" required>
            <?=icon('cal')?>
          </div></div>
        <div class="fld"><label for="slot">Pilih Jam Kunjungan</label>
          <select class="inp" id="slot" name="slot" required>
            <?php foreach($SLOTS as $sl):?><option value="<?=h($sl)?>"><?=h(jam_id($sl))?></option><?php endforeach;?>
          </select></div>
        <div class="fld" style="margin-bottom:0"><p class="lbl">Kuota Tersedia</p>
          <div class="quota-row"><div class="quota-box" id="kuota" aria-live="polite">-/<?=h($rows[0]['quota']??50)?></div>
          <button class="btn-main" type="submit" id="btnAmbil">Ambil Antrian</button></div></div>
      </form>

<?php /* ================= RIWAYAT PEMOHON ================= */ ?>
<?php elseif($page==='riwayat' && $user['role']==='pemohon'): ?>
      <h1 class="page-title t-form">Riwayat Antrian</h1>
      <div class="history">
        <?php foreach($rows as $r):?>
        <article class="ticket">
          <div><p class="t-no"><?=h(nomor_list((int)$r['queue_number']))?></p><p class="t-svc"><?=h($r['service_name'])?></p><p class="t-when"><?=h(tgl_id($r['visit_date']))?> &nbsp;|&nbsp; <?=h(jam_id($r['slot']))?></p></div>
          <span class="t-badge <?=h($r['status'])?>"><?=h(ucfirst($r['status']))?></span>
        </article>
        <?php endforeach;?>
        <?php if(!$rows):?><div class="empty-box">Belum ada riwayat antrian. <a href="index.php?page=ambil">Ambil antrian</a></div><?php endif;?>
      </div>

<?php /* ================= BANTUAN ================= */ ?>
<?php elseif($page==='bantuan'): ?>
      <h1 class="page-title t-form">Bantuan</h1>
      <section class="help-box">
        <?php if($user['role']==='pemohon'):?>
        <p>panduan menggunakan SIPA</p>
        <ol>
          <li>Setelah anda login anda bisa pilih menu Ambil Antrian.</li>
          <li>Pilih jenis layanan, pilih tanggal dan jam kunjungan.</li>
          <li>tekan ambil antrian.</li>
          <li>anda bisa melihat riwayat antrian anda sebelumnya.</li>
          <li>pilih menu riwayat antrian lalu anda bisa melihatnya disana</li>
        </ol>
        <p>silahkan siapkan faktur lunas pembayaran WTO dan<br>harap membawa 3 materai 10.000</p>
        <?php else:?>
        <p>panduan menggunakan SIPA</p>
        <ol>
          <li>Buka menu Daftar dan Riwayat untuk melihat semua antrian dan mengubah statusnya.</li>
          <li>Buka menu Panggil Antrian untuk memanggil antrian berikutnya.</li>
          <li>Setelah dilayani, tekan Selesai agar status pemohon ikut berubah.</li>
        </ol>
        <p>Jangan membagikan kata sandi akun kepada orang lain.</p>
        <?php endif;?>
      </section>

<?php /* ================= PETUGAS / ADMIN: DAFTAR & RIWAYAT ================= */ ?>
<?php elseif($page==='antrian' && in_array($user['role'],['petugas','admin'],true)): ?>
      <h1 class="page-title t-table">Daftar dan Riwayat</h1>
      <div class="table-wrap"><table class="tbl">
        <thead><tr><th>No Antrian</th><th>Nama Pemohon</th><th>Layanan</th><th>Waktu</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach($rows as $r):?>
          <tr>
            <td><?=h(nomor_list((int)$r['queue_number']))?></td>
            <td><?=h($r['applicant'])?></td>
            <td><?=h($r['service_name'])?></td>
            <td><?=h(jam_id($r['slot']))?><span class="date-sub"><?=h(tgl_id($r['visit_date']))?></span></td>
            <td>
              <form method="post" class="inline">
                <input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="queue_status"><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="back" value="antrian">
                <select class="status-select" name="status" aria-label="Status antrian <?=h(nomor((int)$r['queue_number']))?>" data-autosubmit>
                  <?php foreach(['menunggu','dipanggil','dilayani','selesai','batal'] as $st_):?><option value="<?=$st_?>" <?=$r['status']===$st_?'selected':''?>><?=ucfirst($st_)?></option><?php endforeach;?>
                </select>
                <noscript><button class="btn-small" type="submit">Simpan</button></noscript>
              </form>
            </td>
          </tr>
        <?php endforeach;?>
        <?php if(!$rows):?><tr><td colspan="5" class="empty-cell">Belum ada data antrian.</td></tr><?php endif;?>
        </tbody>
      </table></div>

<?php /* ================= PETUGAS: PANGGIL ANTRIAN ================= */ ?>
<?php elseif($page==='panggil' && $user['role']==='petugas'): ?>
      <h1 class="page-title">Panggil Antrian</h1>
      <div class="call-frame">
            <section class="call-box">
        <?php if($next):?>
          <p class="call-num"><?=h(nomor((int)$next['queue_number']))?></p>
          <p><?=h($next['service_name'])?></p>
          <p><strong><?=h($next['applicant'])?></strong></p>
          <p><?=$next['visit_date']!==date('Y-m-d')?h(tgl_label($next['visit_date'])).', ':''?><?=h(jam_id($next['slot']))?></p>
          <div class="call-actions">
            <?=status_form((int)$next['id'],'dipanggil','Panggil','panggil','btn-main')?>
            <form method="post" class="inline">
              <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
              <input type="hidden" name="action" value="queue_skip">
              <input type="hidden" name="id" value="<?=(int)$next['id']?>">
              <button class="btn-main" type="submit">Lewati</button>
            </form>
          </div>
        <?php else:?>
          <p class="call-num">-</p><p>Tidak ada antrian yang menunggu</p>
        <?php endif;?>
      </section>
      <section class="next-box">
        <h3>Antrian Berikutnya</h3>
        <?php if($after):?>
          <div class="next-row">
            <span><?=h(nomor((int)$after['queue_number']))?></span>
            <span class="next-who"><strong><?=h($after['applicant'])?></strong><br><?=h($after['service_name'])?></span>
            <span><?=$after['visit_date']!==date('Y-m-d')?h(tgl_label($after['visit_date'])).', ':''?><?=h(jam_id($after['slot']))?></span>
          </div>
        <?php else:?><p class="muted">Belum ada antrian berikutnya.</p><?php endif;?>
      </section>
      <section class="serving">
        <h2>Sedang Dilayani</h2>
        <?php foreach($serving as $r):?>
        <div class="serving-item">
          <span><?=h(nomor_list((int)$r['queue_number']))?> &nbsp; <?=h($r['applicant'])?> <small class="muted">(<?=h(ucfirst($r['status']))?>)</small></span>
          <span class="btns"><?php if($r['status']==='dipanggil'):?><?=status_form((int)$r['id'],'dilayani','Layani','panggil')?><?php endif;?><?=status_form((int)$r['id'],'selesai','Selesai','panggil')?></span>
        </div>
        <?php endforeach;?>
        <?php if(!$serving):?><p class="muted">Belum ada antrian yang sedang dilayani.</p><?php endif;?>
      </section>
      </div>

<?php /* ================= ADMIN: KELOLA LAYANAN ================= */ ?>
<?php elseif($page==='services' && $user['role']==='admin'): $showForm = $edit || isset($_GET['tambah']); ?>
      <h1 class="page-title strong">Kelola layanan</h1>
      <?php if($showForm):?>
      <form method="post" class="formbox">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="service_save"><input type="hidden" name="id" value="<?=h($edit['id']??'')?>">
        <label>Nama layanan<input class="inp" name="name" required value="<?=h($edit['name']??'')?>"></label>
        <label>Kuota per jadwal<input class="inp" type="number" min="1" name="quota" required value="<?=h($edit['quota']??50)?>"></label>
        <label class="wide">Deskripsi<textarea class="inp" name="description" rows="2"><?=h($edit['description']??'')?></textarea></label>
        <label>Status<select class="inp" name="status"><option value="aktif" <?=($edit['status']??'aktif')==='aktif'?'selected':''?>>Aktif</option><option value="nonaktif" <?=($edit['status']??'')==='nonaktif'?'selected':''?>>Nonaktif</option></select></label>
        <div class="form-actions"><button class="btn-save" type="submit"><?=$edit?'Simpan perubahan':'Simpan'?></button><a class="btn-cancel" href="index.php?page=services">Batal</a></div>
      </form>
      <?php endif;?>
      <div class="toolbar">
        <div class="search"><input type="search" placeholder="cari layanan" aria-label="Cari layanan" data-filter="serviceTable"><?=icon('search')?></div>
        <a class="btn-add" href="index.php?page=services&amp;tambah=1"><?=icon('plus')?>Tambah Layanan</a>
      </div>
      <div class="table-wrap"><table class="tbl-admin" id="serviceTable">
        <thead><tr><th>No</th><th>Nama Layanan</th><th>Status</th><th>Aksi</th></tr></thead>
        <tbody>
        <?php foreach($rows as $i=>$r):?>
          <tr>
            <td><?=$i+1?></td><td><?=h($r['name'])?></td><td><?=pill($r['status'])?></td>
            <td><div class="actions">
              <a class="icon-btn" href="index.php?page=services&amp;edit=<?=$r['id']?>" aria-label="Ubah <?=h($r['name'])?>"><?=icon('edit')?></a>
              <?php if($r['status']==='aktif'):?>
              <form method="post" class="inline" data-confirm="Nonaktifkan layanan ini?"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="service_delete"><input type="hidden" name="id" value="<?=$r['id']?>"><button class="icon-btn" type="submit" aria-label="Nonaktifkan <?=h($r['name'])?>"><?=icon('trash')?></button></form>
              <?php endif;?>
            </div></td>
          </tr>
        <?php endforeach;?>
        <?php if(!$rows):?><tr><td colspan="4">Belum ada layanan.</td></tr><?php endif;?>
        </tbody>
      </table></div>

<?php /* ================= ADMIN: KELOLA PEMOHON / PEGAWAI ================= */ ?>
<?php elseif(in_array($page,['pemohon','pegawai'],true) && $user['role']==='admin'): $showForm = $edit || isset($_GET['tambah']); $isPegawai = $page==='pegawai'; ?>
      <h1 class="page-title strong"><?=$isPegawai?'Kelola Pegawai':'Kelola Pemohon'?></h1>
      <?php if($showForm):?>
      <form method="post" class="formbox">
        <input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="user_save"><input type="hidden" name="id" value="<?=h($edit['id']??'')?>"><input type="hidden" name="back" value="<?=h($page)?>">
        <label>Nama lengkap<input class="inp" name="name" required value="<?=h($edit['name']??'')?>"></label>
        <label>Email<input class="inp" type="email" name="email" required value="<?=h($edit['email']??'')?>"></label>
        <label>Username<input class="inp" name="username" required value="<?=h($edit['username']??'')?>"></label>
        <?php if($isPegawai):?>
        <label>Peran<select class="inp" name="role"><?php foreach(['petugas','admin'] as $ro):?><option value="<?=$ro?>" <?=($edit['role']??'petugas')===$ro?'selected':''?>><?=ucfirst($ro)?></option><?php endforeach;?></select></label>
        <?php else:?><input type="hidden" name="role" value="pemohon"><?php endif;?>
        <label><?=$edit?'Password baru (opsional)':'Password (minimal 8 karakter)'?><input class="inp" type="password" name="password" <?=$edit?'':'required minlength="8"'?> autocomplete="new-password"></label>
        <label>Status<select class="inp" name="status"><option value="aktif" <?=($edit['status']??'aktif')==='aktif'?'selected':''?>>Aktif</option><option value="nonaktif" <?=($edit['status']??'')==='nonaktif'?'selected':''?>>Nonaktif</option></select></label>
        <div class="form-actions"><button class="btn-save" type="submit"><?=$edit?'Simpan perubahan':'Simpan'?></button><a class="btn-cancel" href="index.php?page=<?=h($page)?>">Batal</a></div>
      </form>
      <?php endif;?>
      <div class="toolbar">
        <div class="search"><input type="search" placeholder="cari nama" aria-label="Cari nama" data-filter="userTable"><?=icon('search')?></div>
        <a class="btn-add" href="index.php?page=<?=h($page)?>&amp;tambah=1"><?=icon('plus')?>Tambah Nama</a>
      </div>
      <div class="table-wrap"><table class="tbl-admin" id="userTable">
        <thead><tr><th>No</th><th><?=$isPegawai?'Nama Pegawai':'Nama Pemohon'?></th><th>Email</th><th>Status</th><th>Aksi</th></tr></thead>
        <tbody>
        <?php foreach($rows as $i=>$r):?>
          <tr>
            <td><?=$i+1?></td>
            <td><?=h($r['name'])?><?php if($isPegawai):?><small><?=h(ucfirst($r['role']))?></small><?php endif;?></td>
            <td><?=h($r['email'])?></td>
            <td><?=pill($r['status'])?></td>
            <td><div class="actions">
              <a class="icon-btn" href="index.php?page=<?=h($page)?>&amp;edit=<?=$r['id']?>" aria-label="Ubah <?=h($r['name'])?>"><?=icon('edit')?></a>
              <?php if((int)$r['id']!==(int)$user['id'] && $r['status']==='aktif'):?>
              <form method="post" class="inline" data-confirm="Nonaktifkan akun ini?"><input type="hidden" name="csrf" value="<?=h(csrf_token())?>"><input type="hidden" name="action" value="user_delete"><input type="hidden" name="id" value="<?=$r['id']?>"><input type="hidden" name="back" value="<?=h($page)?>"><button class="icon-btn" type="submit" aria-label="Nonaktifkan <?=h($r['name'])?>"><?=icon('trash')?></button></form>
              <?php endif;?>
            </div></td>
          </tr>
        <?php endforeach;?>
        <?php if(!$rows):?><tr><td colspan="5">Belum ada data.</td></tr><?php endif;?>
        </tbody>
      </table></div>

<?php elseif($page==='forbidden'): ?>
      <h1 class="page-title t-form">Akses Ditolak</h1>
      <section class="help-box"><p>Akun kamu tidak memiliki izin untuk membuka halaman tersebut.</p></section>
<?php endif;?>
    </main>
  </div>
</div>
<script src="assets/app.js"></script>
<?php endif;?>
<?php if(in_array($page,['login','register'],true)):?><script src="assets/app.js"></script><?php endif;?>
</body>
</html>
