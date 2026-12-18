<?php
function redirect(string $page): never { header('Location: index.php?page='.rawurlencode($page)); exit; }
function flash(string $type,string $message): void { $_SESSION['flash_'.$type]=$message; }
function csrf_token(): string { if(empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32)); return $_SESSION['csrf']; }
function verify_csrf(): void { if(!hash_equals($_SESSION['csrf']??'',$_POST['csrf']??'')){ http_response_code(419); exit('Sesi formulir tidak valid. Muat ulang halaman lalu coba kembali.'); } }
function require_login(): void { if(empty($_SESSION['user'])) redirect('login'); }

/* ---------- Helper tampilan (mengikuti desain Figma) ---------- */
function nomor(int $n): string { return sprintf('A-%03d', $n); }        // A-013
function nomor_list(int $n): string { return sprintf('A - %03d', $n); } // A - 005
function jam_id(string $slot): string { return str_replace(':', '.', $slot); } // 09:00 - 09:15 -> 09.00 - 09.15
function tgl_id(string $date): string {
  $b = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
  $t = strtotime($date);
  return date('j', $t).' '.strtoupper($b[(int)date('n', $t) - 1]).' '.date('Y', $t); // 25 MARET 2026
}
function tgl_label(string $date): string {
  if ($date === date('Y-m-d')) return 'Hari ini';
  if ($date === date('Y-m-d', strtotime('+1 day'))) return 'Besok';
  return tgl_id($date);
}
function pill(string $status): string {
  $aktif = $status === 'aktif';
  return '<span class="pill '.($aktif ? 'aktif' : 'nonaktif').'">'.($aktif ? 'Aktif' : 'Nonaktif').'</span>';
}
function status_form(int $id, string $status, string $label, string $back, string $cls = 'btn-small'): string {
  return '<form method="post" class="inline"><input type="hidden" name="csrf" value="'.h(csrf_token()).'">'
    .'<input type="hidden" name="action" value="queue_status"><input type="hidden" name="id" value="'.$id.'">'
    .'<input type="hidden" name="status" value="'.h($status).'"><input type="hidden" name="back" value="'.h($back).'">'
    .'<button class="'.h($cls).'" type="submit">'.h($label).'</button></form>';
}
function icon(string $name): string {
  static $i = null;
  if ($i === null) {
    $a = 'aria-hidden="true" focusable="false"';
    $i = [
      'home'    => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"><path d="M5 24 24 6l19 18M11 20v22h9V30h8v12h9V20"/></svg>',
      'ambil'   => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"><path d="M6 8h32v14M6 8v34M6 18h32M6 28h16M16 8v34M30 36h14M37 29v14"/></svg>',
      'riwayat' => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M9 14A18 18 0 1 1 6 26M9 6v9h9M24 14v11l-7 5"/></svg>',
      'bantuan' => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"><circle cx="24" cy="24" r="19"/><path d="M18 19a6 6 0 1 1 9 5c-2 1.5-3 2.5-3 5M24 35v.5"/></svg>',
      'keluar'  => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 8H10v32h10M18 24h24M34 15l9 9-9 9"/></svg>',
      'daftar'  => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"><rect x="8" y="9" width="32" height="34" rx="2"/><path d="M17 5h14v8H17zM18 33l10-10 4 4-10 10-5 1z"/></svg>',
      'panggil' => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><path d="M24 4v24M14 20l10 10 10-10M6 28v14h36V28"/></svg>',
      'layanan' => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><rect x="6" y="8" width="36" height="28" rx="3"/><path d="M6 28h36M16 40h16"/></svg>',
      'kelola'  => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="17" cy="14" r="7"/><path d="M4 42v-6c0-5 5-9 13-9M31 22l3-1 3 1 1 3 3 1v3l-2 2v3l-3 1-2 2h-3l-2-2-3-1v-3l-2-2v-3l3-1z"/><circle cx="34" cy="30" r="3"/></svg>',
      'user'    => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"><circle cx="24" cy="14" r="8"/><path d="M8 42c0-9 7-14 16-14s16 5 16 14z"/></svg>',
      'cal'     => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linejoin="round"><rect x="6" y="10" width="36" height="32" rx="2"/><path d="M6 20h36M15 5v9M33 5v9M14 26h20M14 32h20M14 38h20M20 24v16M28 24v16"/></svg>',
      'search'  => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="5" stroke-linecap="round"><circle cx="20" cy="20" r="13"/><path d="m30 30 13 13"/></svg>',
      'edit'    => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3" stroke-linejoin="round"><path d="M33 7l8 8L16 40l-10 3 3-10z"/></svg>',
      'trash'   => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round"><path d="M8 11h32M18 11V6h12v5M11 11l2 32h22l2-32M19 19v17M24 19v17M29 19v17"/></svg>',
      'plus'    => '<svg '.$a.' viewBox="0 0 48 48" fill="none" stroke="currentColor" stroke-width="7" stroke-linecap="round"><path d="M24 6v36M6 24h36"/></svg>',
    ];
  }
  return $i[$name] ?? '';
}
