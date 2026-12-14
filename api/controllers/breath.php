<?php
/**
 * 呼吸阀调校报告 —— 后台 Demo 提交表单
 *
 *  字段定义复用 lib/breath_valve_docx.php 的 breath_valve_fields()，
 *  与校验报告/记录字段完全独立。提交后调用 build_breath_valve_docx() 按模板生成 docx，
 *  记录入库 breath_report（按站点隔离），前端拿到 id + st 后可在线预览 / 下载报告。
 */

require_once __DIR__ . '/../lib/breath_valve_docx.php';

/** 日期字段（前端用日期选择器，后端归一化） */
function breath_date_field_keys()
{
    return ['breath_calib_date', 'breath_next_calib_date', 'breath_inspector_date', 'breath_approver_date'];
}

/** 提交时自动生成的日期字段（表单无需填写，全部按服务器当天生成） */
function breath_auto_date_keys()
{
    return ['breath_calib_date', 'breath_next_calib_date', 'breath_inspector_date', 'breath_approver_date'];
}

/**
 * 计算自动日期：调校日期=今天，下次调校=+1年-1天，校验/审批日期与调校日期同一天
 * （与校验报告口径一致：2026-12-14 → 下次 2027-12-13）
 */
function breath_auto_dates($today = null)
{
    $ts = $today ? strtotime((string) $today) : time();
    $calib = date('Y-m-d', $ts);
    $next = date('Y-m-d', strtotime('+1 year -1 day', $ts));
    return [$calib, $next, $calib, $calib];
}

/** 表单分组：把 23 个字段按报告版式分组，前端按分组渲染 */
function breath_field_groups()
{
    return [
        ['title' => '基本信息', 'keys' => [
            'breath_report_no', 'breath_cust_name', 'breath_address',
            'breath_contact', 'breath_tel', 'breath_manufacturer',
        ]],
        ['title' => '阀门信息', 'keys' => [
            'breath_valve_model', 'breath_dn', 'breath_serial_no',
            'breath_location', 'breath_valve_type',
        ]],
        ['title' => '压力参数', 'keys' => [
            'breath_req_out_press', 'breath_req_in_press', 'breath_out_press', 'breath_in_press',
        ]],
        ['title' => '泄漏量', 'keys' => [
            'breath_out_leak', 'breath_out_leak_test_press', 'breath_in_leak', 'breath_in_leak_test_press',
        ]],
        // 日期不展示：4 个日期在提交时由服务器统一生成（见 breath_auto_dates）
    ];
}

/**
 * GET /breath/fields —— 表单字段元数据（前端动态渲染）
 * 返回 { fields: {key:{label,hint,date}}, groups: [...] }
 */
function api_breath_fields()
{
    $defs = breath_valve_fields();
    $dates = array_flip(breath_date_field_keys());
    $autoDates = array_flip(breath_auto_date_keys());
    $fields = [];
    foreach ($defs as $key => $def) {
        $fields[$key] = [
            'key'   => $key,
            'label' => $def[0],
            'hint'  => isset($def[1]) ? $def[1] : '',
            'date'  => isset($dates[$key]) ? 1 : 0,
            'auto'  => isset($autoDates[$key]) ? 1 : 0,
        ];
    }
    // 下发给前端 4 个自动日期（后端提交时仍会按服务器日期重新计算并覆盖）
    list($calibDate, $nextDate, $inspectorDate, $approverDate) = breath_auto_dates();
    ok(['fields' => $fields, 'groups' => breath_field_groups(), 'autoDates' => [
        'breath_calib_date'      => $calibDate,
        'breath_next_calib_date' => $nextDate,
        'breath_inspector_date'  => $inspectorDate,
        'breath_approver_date'   => $approverDate,
    ]]);
}

/** 记录行 → 前端输出（带站点令牌 st 供报告入口使用） */
function breath_row_out($r)
{
    return [
        'id'         => (int) $r['id'],
        'siteId'     => (int) $r['site_id'],
        'siteName'   => isset($r['site_name']) ? (string) $r['site_name'] : '',
        'reportNo'   => (string) $r['report_no'],
        'custName'   => (string) $r['cust_name'],
        'data'       => json_decode($r['data'], true) ?: [],
        'hasDocx'    => (string) $r['docx_path'] !== '' ? 1 : 0,
        'st'         => link_token_make('br', (string) $r['id'], (int) $r['site_id']),
        'createBy'   => (string) ($r['create_by'] ?? ''),
        'createTime' => (string) ($r['create_time'] ?? ''),
    ];
}

/**
 * 入库（可选生成 docx，登录提交 / 设备免登录上传共用）
 * 同一站点 + 报告编号视为同一条记录：重复上传覆盖原记录，不再新增。
 * @param int $siteId 记录归属站点
 * @param string $createBy 提交人标识
 * @param bool $generateDocx 是否生成 docx（HMI 纯上传传 false）
 */
function breath_submit_record($siteId, $createBy, $generateDocx = true)
{
    $siteId = (int) $siteId;
    if ($siteId <= 0) err('当前账号未分配站点，无法提交');

    // 采集 23 个字段（只取白名单内的键）
    $defs = breath_valve_fields();
    $data = [];
    foreach (array_keys($defs) as $key) {
        $v = param($key, '');
        $data[$key] = is_scalar($v) ? (string) $v : '';
    }
    // HMI 判定字段（不占模板 23 字段，仅用于生成报告时替换写死的“合格”）
    foreach (breath_valve_verdict_keys() as $key) {
        $v = param($key, '');
        $data[$key] = is_scalar($v) ? (string) $v : '';
    }
    // 自动日期：4 个日期全部忽略前端传值，以服务器提交当天为准
    // 调校/校验人员/审批日期 = 提交当天；下次调校 = +1年-1天
    // 例：2026-12-14 → 调校 2026-12-14，下次调校 2027-12-13，校验/审批 2026-12-14
    list($calibDate, $nextDate, $inspectorDate, $approverDate) = breath_auto_dates();
    $data['breath_calib_date'] = $calibDate;
    $data['breath_next_calib_date'] = $nextDate;
    $data['breath_inspector_date'] = $inspectorDate;
    $data['breath_approver_date'] = $approverDate;

    $reportNo = trim($data['breath_report_no']);
    $custName = trim($data['breath_cust_name']);
    if ($reportNo === '') err('请填写报告编号');
    if ($custName === '') err('请填写使用单位');

    $json = json_encode($data, JSON_UNESCAPED_UNICODE);

    // 同站点 + 同报告编号 → 覆盖原记录（重新上传不新增行）
    $exist = q_one(
        'SELECT id, docx_path FROM breath_report WHERE site_id = ? AND report_no = ? AND is_del = 0 ORDER BY id ASC LIMIT 1',
        [$siteId, $reportNo]
    );
    $overwritten = $exist ? 1 : 0;
    if ($exist) {
        $id = (int) $exist['id'];
        // 旧 docx / PDF 缓存一并清掉，避免 B 端预览看到旧数据
        if ((string) ($exist['docx_path'] ?? '') !== '') {
            $oldDocx = dirname(__DIR__) . '/' . ltrim((string) $exist['docx_path'], '/');
            if (is_file($oldDocx)) @unlink($oldDocx);
        }
        @unlink(dirname(__DIR__) . '/uploads/report/breath/s' . $siteId . '/br' . $id . '.pdf');
        q_update('breath_report', [
            'cust_name'   => $custName,
            'data'        => $json,
            'docx_path'   => '',
            'create_time' => date('Y-m-d H:i:s'),
            'create_by'   => (string) $createBy,
            'is_del'      => 0,
        ], 'id = ?', [$id]);
    } else {
        $id = q_insert('breath_report', [
            'site_id'   => $siteId,
            'report_no' => $reportNo,
            'cust_name' => $custName,
            'data'      => $json,
            'docx_path' => '',
            'create_by' => (string) $createBy,
        ]);
    }

    // HMI 纯上传只入库，不生成 docx；后台 Demo 提交仍按模板生成
    if ($generateDocx) {
        $tmp = build_breath_valve_docx($data, $siteId);
        $relPath = '';
        if ($tmp !== '' && is_file($tmp)) {
            $dir = dirname(__DIR__) . '/uploads/report/breath/s' . $siteId;
            @mkdir($dir, 0777, true);
            $dest = $dir . '/br' . $id . '.docx';
            if (@rename($tmp, $dest) || @copy($tmp, $dest)) {
                @unlink($tmp);
                $relPath = 'uploads/report/breath/s' . $siteId . '/br' . $id . '.docx';
            }
        }
        if ($relPath !== '') {
            q_update('breath_report', ['docx_path' => $relPath], 'id = ?', [$id]);
        }
    }

    // 回读整行，返回给前端（含 st）；overwritten 标记本次是覆盖还是新增
    $row = q_one('SELECT r.*, s.name AS site_name FROM breath_report r LEFT JOIN site s ON s.id = r.site_id WHERE r.id = ?', [$id]);
    $out = breath_row_out($row);
    $out['overwritten'] = $overwritten;
    ok($out);
}

/**
 * POST /breath/submit —— 后台登录后提交
 * 站点归属：非超管强制本站；超管可按 siteId 指定，缺省取 current_site_id()。
 */
function api_breath_submit()
{
    $user = current_user(true);
    breath_submit_record(current_site_id(), (string) ($user['account'] ?? ''));
}

/** 免登录上传密钥校验：请求头 X-Upload-Key 或参数 uploadKey */
function breath_upload_key_ok()
{
    $key = '';
    if (!empty($_SERVER['HTTP_X_UPLOAD_KEY'])) {
        $key = trim((string) $_SERVER['HTTP_X_UPLOAD_KEY']);
    }
    if ($key === '') $key = trim((string) param('uploadKey', ''));
    if ($key === '' || !defined('BREATH_UPLOAD_KEY') || BREATH_UPLOAD_KEY === '') return false;
    return hash_equals((string) BREATH_UPLOAD_KEY, $key);
}

/**
 * POST /breath/upload —— HMI / 采集机免登录上传
 * 凭证：X-Upload-Key（或 uploadKey），站点：siteId（缺省 BREATH_UPLOAD_SITE_ID）。
 * 不需要用户 token，只按站点隔离入库，不生成 docx；后台 Demo 提交仍生成 docx。
 */
function api_breath_upload()
{
    if (!breath_upload_key_ok()) err('上传密钥错误', 403);

    $siteId = (int) param('siteId', 0);
    if ($siteId <= 0 && defined('BREATH_UPLOAD_SITE_ID')) $siteId = (int) BREATH_UPLOAD_SITE_ID;
    if ($siteId <= 0) err('缺少站点 siteId', 400);
    $site = q_one('SELECT id FROM site WHERE id = ? AND is_del = 0 AND status = 1', [$siteId]);
    if (!$site) err('站点不存在或已停用', 400);

    breath_submit_record($siteId, '设备上传', false);
}

/**
 * GET /breath/list —— 提交记录列表
 * 普通账号仅本站；超管可传 siteId 筛选。
 */
function api_breath_list()
{
    [$page, $limit, $offset] = page_params();
    $where = ['r.is_del = 0'];
    $args = [];
    $scope = site_scope('r');
    if ($scope !== '') $where[] = substr($scope, strlen(' AND '));

    // 超管按站点筛选
    if (is_super_admin_user(current_user(false))) {
        $siteId = (int) param('siteId', 0);
        if ($siteId > 0) { $where[] = 'r.site_id = ?'; $args[] = $siteId; }
    }
    $keyword = trim((string) param('keyword', ''));
    if ($keyword !== '') {
        $where[] = '(r.report_no LIKE ? OR r.cust_name LIKE ?)';
        $args[] = '%' . $keyword . '%';
        $args[] = '%' . $keyword . '%';
    }
    $whereSql = implode(' AND ', $where);
    $total = q_scalar('SELECT COUNT(*) FROM breath_report r WHERE ' . $whereSql, $args);
    $rows = q_all(
        'SELECT r.*, s.name AS site_name FROM breath_report r LEFT JOIN site s ON s.id = r.site_id WHERE '
        . $whereSql . ' ORDER BY r.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset,
        $args
    );
    ok(page_data(array_map('breath_row_out', $rows), $total, $page, $limit));
}

/** GET /breath/detail —— 单条详情（带 st） */
function api_breath_detail()
{
    $id = (int) param('id', 0);
    if ($id <= 0) err('缺少记录 id');
    $row = q_one('SELECT r.*, s.name AS site_name FROM breath_report r LEFT JOIN site s ON s.id = r.site_id WHERE r.id = ? AND r.is_del = 0', [$id]);
    if (!$row) err('记录不存在', 404);
    assert_site_owner($row);
    ok(breath_row_out($row));
}

/** POST /breath/delete —— 删除记录（逻辑删除，站点隔离） */
function api_breath_delete()
{
    $id = (int) param('id', 0);
    if ($id <= 0) err('缺少记录 id');
    $row = q_one('SELECT * FROM breath_report WHERE id = ? AND is_del = 0', [$id]);
    if (!$row) err('记录不存在', 404);
    assert_site_owner($row);
    q_update('breath_report', ['is_del' => 1], 'id = ?', [$id]);
    ok(['id' => $id]);
}
