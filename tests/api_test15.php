<?php
// Kiểm tra các bản vá v2.7.1: DB có dấu gạch ngang, xóa restic key khi xóa kho, giữ tác vụ pending khi cắt hàng đợi, dọn thư mục tạm trong tmp/.

// 1. Database có dấu gạch ngang được phép khôi phục và tải về
$bh = [
    'id' => 'bkp_my-shop_20261218_010000_aaaa',
    'username' => 'my-shop',
    'domains' => ['my-shop.vn'],
    'databases' => ['my-shop_wp', 'my-shop_crm-v2'],
    'emails' => [],
];
$ah = ['username' => 'my-shop', 'domains' => ['my-shop.vn']];
$rs = WNBEngine::restoreSelection($bh, $ah, 'databases', ['my-shop_wp', 'my-shop_crm-v2', 'my-shop_bad;rm']);
ok($rs['databases'] === ['my-shop_wp', 'my-shop_crm-v2'], 'v2.7.1: restoreSelection cho phép tên database có dấu gạch ngang');
$ds = WNBEngine::downloadSelection($bh, 'databases', ['my-shop_wp', 'my-shop_crm-v2']);
ok($ds['databases'] === ['my-shop_wp', 'my-shop_crm-v2'], 'v2.7.1: downloadSelection cho phép tên database có dấu gạch ngang');

// 2. Xóa kho restic thì xóa luôn file khóa restic_<id>.key
$ac = tok('admin', 'admin');
$r = call('admin', 'admin', [
    'action' => 'dest_save', 'type' => 's3', 'name' => 'Temp Restic Key', 'subpath' => 'bucket-temp/k1',
    'format' => 'restic', 'p_provider' => 'Other', 'p_endpoint' => 's3.example.com', 'p_access_key_id' => 'AK', 'p_secret_access_key' => 'SK',
    'csrf' => $ac,
]);
ok($r['ok'], 'v2.7.1: tạo kho restic tạm');
$tmpDest = null;
foreach (WNBStorage::read('destinations') as $d) {
    if (($d['name'] ?? '') === 'Temp Restic Key') {
        $tmpDest = $d;
    }
}
ok($tmpDest !== null && is_file(WNBRestic::keyFile($tmpDest['id'])), 'v2.7.1: file restic key được tạo');
$del = call('admin', 'admin', ['action' => 'dest_delete', 'id' => $tmpDest['id'], 'csrf' => $ac]);
ok($del['ok'] && !is_file(WNBRestic::keyFile($tmpDest['id'])), 'v2.7.1: dest_delete xóa luôn file restic key');

// 3. Hàng đợi > 1000 mục không cắt mất tác vụ đang pending/running
$origQueue = WNBStorage::read('queue');
$seedQ = [];
for ($i = 0; $i < 999; $i++) {
    $seedQ[] = ['id' => 'task_done_' . $i, 'type' => 'backup', 'username' => 'shopgiay', 'status' => 'completed', 'created_at' => WNB::now()];
}
$seedQ[] = ['id' => 'task_old_pending', 'type' => 'backup', 'username' => 'shopgiay', 'status' => 'pending', 'created_at' => WNB::now()];
WNBStorage::write('queue', $seedQ);
WNBEngine::enqueue(['type' => 'backup', 'username' => 'nhakhoa', 'initiated_by' => 'admin']);
$afterQ = WNBStorage::read('queue');
$qIds = array_column($afterQ, 'id');
ok(in_array('task_old_pending', $qIds, true) && count($afterQ) === 1000, 'v2.7.1: enqueue giữ lại tác vụ pending ở cuối hàng đợi');
WNBStorage::write('queue', $origQueue);

// 4. cleanup() xóa cả thư mục tạm sót trong tmp/
$staleDir = WNBStorage::path('tmp/dbjobs_stale_test');
@mkdir($staleDir, 0700, true);
file_put_contents($staleDir . '/0.sh', "echo hi\n");
@touch($staleDir, time() - 7200);
WNBEngine::cleanup();
ok(!is_dir($staleDir), 'v2.7.1: cleanup xóa thư mục tạm quá hạn trong tmp/');

// 5. backups.json và queue.json lưu gọn (không pretty-print) để giảm dung lượng
$rawBackups = (string)file_get_contents(WNBStorage::path('backups.json'));
ok(strpos($rawBackups, "\n") === false, 'v2.7.1: backups.json lưu dạng compact JSON');
ok(is_array(WNBEngine::healthIssues(WNBStorage::read('backups'))), 'v2.7.1: healthIssues nhận danh sách backups truyền vào');
