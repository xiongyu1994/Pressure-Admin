<?php
/** 收费标准管理（fee_rule 表）
 *
 *  规则一行 = 一个收费档位：
 *    接口类型（未知/丝口/法兰） + 公称压力区间 [press_min, press_max)
 *    + 整定压力区间 [setting_min, setting_max) + 公称直径区间 [dia_min, dia_max)
 *    → 费用计算公式 formula（纯数字=固定费用；DN*N=公称直径×N）+ 收费文件编号
 *
 *  权限由 index.php 路由表统一校验：system:feeRule / system:feeRule:*
 */

const FEE_RULE_PORTS = ['未知', '丝口', '法兰'];

/** 校验并归一化公式：数字 或 DN*N（N 为数字）；返回 [ok, 值] */
function fee_rule_check_formula($v)
{
    $v = strtoupper(trim((string) $v));
    if ($v === '') return ['', '请输入费用计算公式'];
    if (preg_match('/^\d+(\.\d+)?$/', $v)) return [$v, ''];
    if (preg_match('/^DN\*\d+(\.\d+)?$/', $v)) return [$v, ''];
    return ['', '费用计算公式格式错误，支持数字或 DN*N 系数格式'];
}

/** 区间字段归一化：返回 [min, max] 或 null（msg） */
function fee_rule_pair($lo, $hi, $label)
{
    $lo = $lo === null || $lo === '' ? null : (float) $lo;
    $hi = $hi === null || $hi === '' ? null : (float) $hi;
    if ($lo === null || $hi === null) return [null, null, "请完整输入{$label}区间"];
    if ($lo < 0 || $hi <= 0) return [null, null, "{$label}区间数值不合法"];
    if ($lo >= $hi) return [null, null, "{$label}区间下限须小于上限"];
    return [$lo, $hi, ''];
}

function fee_rule_row($r)
{
    return [
        'id'         => (int) $r['id'],
        'siteId'     => (int) ($r['site_id'] ?? 0),
        'siteName'   => isset($r['site_name']) ? (string) $r['site_name'] : '',
        'portType'   => (string) $r['port_type'],
        'pressMin'   => (float) $r['press_min'],
        'pressMax'   => (float) $r['press_max'],
        'settingMin' => (float) $r['setting_min'],
        'settingMax' => (float) $r['setting_max'],
        'diaMin'     => (float) $r['dia_min'],
        'diaMax'     => (float) $r['dia_max'],
        'formula'    => (string) $r['formula'],
        'fileNo'     => (string) $r['file_no'],
        'status'     => (int) $r['status'] === 1,
        'createTime' => $r['create_time'],
    ];
}

/** GET /system/feeRule/list {portType?, page?, limit?} */
function api_fee_rule_list()
{
    // 站点隔离：非超管只看本站点收费标准；站点的筛选下拉由 /system/site/list 一并隔离
    $where = ['f.is_del = 0' . site_scope_on('f.site_id')];
    $args = [];
    $siteId = (int) param('siteId', 0);
    if ($siteId) {
        $where[] = 'f.site_id = ?';
        $args[] = $siteId;
    }
    $port = trim((string) param('portType', ''));
    if ($port !== '') {
        $where[] = 'f.port_type = ?';
        $args[] = $port;
    }
    $cond = implode(' AND ', $where);
    $total = (int) q_scalar("SELECT COUNT(*) FROM fee_rule f WHERE $cond", $args);
    $page = max(1, (int) param('page', 1));
    $limit = max(1, min(200, (int) param('limit', 15)));
    $rows = q_all(
        "SELECT f.*, s.name AS site_name FROM fee_rule f LEFT JOIN site s ON s.id = f.site_id AND s.is_del = 0
         WHERE $cond ORDER BY f.site_id, f.port_type, f.press_min, f.setting_min, f.dia_min, f.id LIMIT " . (($page - 1) * $limit) . ',' . $limit,
        $args
    );
    ok(page_data(array_map('fee_rule_row', $rows), $total, $page, $limit));
}

/** 公共字段提取（add/update 共用）；出错直接 err */
function fee_rule_payload()
{
    $port = trim((string) param('portType', ''));
    if (!in_array($port, FEE_RULE_PORTS, true)) err('接口类型必须是：未知 / 丝口 / 法兰');

    [$pMin, $pMax, $msg] = fee_rule_pair(param('pressMin'), param('pressMax'), '公称压力');
    if ($msg !== '') err($msg);
    [$sMin, $sMax, $msg] = fee_rule_pair(param('settingMin'), param('settingMax'), '整定压力');
    if ($msg !== '') err($msg);
    [$dMin, $dMax, $msg] = fee_rule_pair(param('diaMin'), param('diaMax'), '公称直径');
    if ($msg !== '') err($msg);

    [$formula, $msg] = fee_rule_check_formula(param('formula', ''));
    if ($msg !== '') err($msg);

    $fileNo = trim((string) param('fileNo', ''));
    if ($fileNo === '') err('请输入收费文件编号');

    return [
        'port_type'   => $port,
        'press_min'   => $pMin,
        'press_max'   => $pMax,
        'setting_min' => $sMin,
        'setting_max' => $sMax,
        'dia_min'     => $dMin,
        'dia_max'     => $dMax,
        'formula'     => $formula,
        'file_no'     => $fileNo,
    ];
}

/** POST /system/feeRule/add */
function api_fee_rule_add()
{
    $data = fee_rule_payload();
    $siteId = (int) param('siteId', 0);
    if (user_site_ids()) $siteId = current_site_id();   // 非超管只能在本站点下建规则
    if (!$siteId) err('请选择站点');
    $data['site_id'] = $siteId;
    $data['status'] = (int) param('status', 1) === 0 ? 0 : 1;
    ok(['id' => q_insert('fee_rule', $data)]);
}

/** POST /system/feeRule/update {id, ...} */
function api_fee_rule_update()
{
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');
    $rule = q_one('SELECT site_id FROM fee_rule WHERE id = ? AND is_del = 0', [$id]);
    if (!$rule) err('收费标准不存在');
    assert_site_owner($rule, '收费标准不存在或无权操作');
    $data = fee_rule_payload();
    // 非超管不能把规则挪到别的站点；超管可指定
    $data['site_id'] = user_site_ids() ? current_site_id() : (int) param('siteId', $rule['site_id']);
    if (param('status') !== null) $data['status'] = (int) param('status') === 0 ? 0 : 1;
    q_update('fee_rule', $data, 'id = ?', [$id]);
    ok(null);
}

/** POST /system/feeRule/status {id, status} */
function api_fee_rule_status()
{
    $id = (int) param('id', 0);
    $status = (int) param('status', 1);
    if (!$id) err('缺少参数 id');
    $rule = q_one('SELECT site_id FROM fee_rule WHERE id = ? AND is_del = 0', [$id]);
    if (!$rule) err('收费标准不存在');
    assert_site_owner($rule, '收费标准不存在或无权操作');
    q_update('fee_rule', ['status' => $status === 0 ? 0 : 1], 'id = ?', [$id]);
    ok(null);
}

/** POST /system/feeRule/delete {id} */
function api_fee_rule_delete()
{
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');
    $rule = q_one('SELECT site_id FROM fee_rule WHERE id = ? AND is_del = 0', [$id]);
    if (!$rule) err('收费标准不存在');
    assert_site_owner($rule, '收费标准不存在或无权操作');
    q_update('fee_rule', ['is_del' => 1], 'id = ?', [$id]);
    ok(null);
}
