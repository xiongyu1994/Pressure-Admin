<?php
/** 安全阀字段：camelCase（前端） ↔ snake_case（数据库）映射 */

$VALVE_FIELDS = [
    'equipType'             => 'equip_type',
    'protectedEquipType'    => 'protected_equip_type',
    'workingMedia'          => 'working_media',
    'setPress'              => 'set_press',
    'workingPress'          => 'working_press',
    'designPress'           => 'design_press',
    'workingTemp'           => 'working_temp',
    'tagNo'                 => 'tag_no',
    'idNo'                  => 'id_no',
    'vavleModel'            => 'vavle_model',
    'vavleType'             => 'vavle_type',
    'manufacturer'          => 'manufacturer',
    'licenseNo'             => 'license_no',
    'diameterNominal'       => 'diameter_nominal',
    'seatSize'              => 'seat_size',
    'pressNominal'          => 'press_nominal',
    'pressClassRangeMin'    => 'press_class_range_min',
    'pressClassRangeMax'    => 'press_class_range_max',
    'manuDate'              => 'manu_date',
    'manuNo'                => 'manu_no',
    'tightnessPress'        => 'tightness_press',
    'pressCorrection'       => 'press_correction',
    'isNew'                 => 'is_new',
    'isRemovedCleaning'     => 'is_removed_cleaning',
    'isComplete'            => 'is_complete',
    'isNameplate'           => 'is_nameplate',
    'parity'                => 'parity',
    'checkMethod'           => 'check_method',
    'periodYears'           => 'period_years',
];

/** 安全阀库（safety_valve）独有字段：状态 / 唯一识别 / 检验时间等池元数据 */
$VALVE_LIB_ONLY_FIELDS = [
    'status'                => 'status',
    'uniqueCode'            => 'unique_code',
    'checkTime'             => 'check_time',
    'nextCheckTime'         => 'next_check_time',
    'custName'              => 'cust_name',
    'region'                => 'region',
];

/** 安全阀库字段集 = 基础字段 + 池元数据（valve_to_row($v, true) / valve_row 使用） */
$VALVE_LIB_FIELDS = array_merge($VALVE_FIELDS, $VALVE_LIB_ONLY_FIELDS);

/** 把前端传来的阀门对象转成数据库行（$lib=true 时包含安全阀库专属字段，用于 safety_valve） */
function valve_to_row($valve, $lib = false)
{
    global $VALVE_FIELDS, $VALVE_LIB_FIELDS;
    $fields = $lib ? $VALVE_LIB_FIELDS : $VALVE_FIELDS;
    $row = [];
    foreach ($fields as $camel => $snake) {
        if (isset($valve[$camel])) {
            $row[$snake] = $valve[$camel];
        } elseif (isset($valve[$snake])) {
            $row[$snake] = $valve[$snake];
        }
    }
    return $row;
}

/** 数据库行转前端驼峰结构（字段存在才输出，兼容两张表） */
function valve_row($row)
{
    global $VALVE_LIB_FIELDS;
    $out = ['id' => isset($row['id']) ? (int) $row['id'] : null];
    foreach ($VALVE_LIB_FIELDS as $camel => $snake) {
        if (array_key_exists($snake, $row)) {
            $out[$camel] = $row[$snake];
        }
    }
    return $out;
}

/** 审核人姓名：系统账号中身份为审核员的最新账号（与报告审核签名口径一致），每次请求只查一次 */
function auditor_name()
{
    static $name = null;
    if ($name !== null) return $name;
    $name = '';
    try {
        $u = q_one(
            "SELECT name FROM sys_user
              WHERE is_del = 0 AND status = 1 AND (identity = '审核员' OR identity LIKE '%审核%')
              ORDER BY (identity = '审核员') DESC, id DESC LIMIT 1"
        );
        if ($u) $name = (string) $u['name'];
    } catch (Exception $e) { $name = ''; }
    return $name;
}

/** 工单行输出（含阀门快照字段驼峰化） */
function workorder_row($row)
{
    global $VALVE_FIELDS;
    $out = [
        'id'           => (int) $row['id'],
        'commissionId' => (int) $row['commission_id'],
        'code'         => $row['code'],
        'orderCode'    => $row['order_code'],
        'auditorName'  => (isset($row['auditor']) && $row['auditor'] !== '') ? $row['auditor'] : auditor_name(),
        'custName'     => $row['cust_name'],
        'client'       => $row['client'],
        'clientTel'    => $row['client_tel'],
        'status'       => $row['status'],
        'rejectReason' => $row['reject_reason'],
        'inspector'    => $row['inspector'],
        'inspectorTime'=> $row['inspector_time'],
        // 所属站点名：列表 SQL LEFT JOIN site 带出（site_name），用于超管的全站点页面
        'siteName'     => isset($row['site_name']) ? (string) $row['site_name'] : '',
        'auditTime'    => $row['audit_time'] ?? null,
        'approveTime'  => $row['approve_time'] ?? null,
        'updateTime'   => $row['update_time'],
        'createTime'   => $row['create_time'],
    ];
    foreach ($VALVE_FIELDS as $camel => $snake) {
        if (array_key_exists($snake, $row)) {
            $out[$camel] = $row[$snake];
        }
    }
    // 检验结果
    if (isset($row['r_id']) && $row['r_id']) {
        $out['result'] = result_row($row);
    } elseif (isset($row['r_test_status']) && $row['r_test_status'] !== null) {
        $out['result'] = result_row($row);
    }
    // 公开入口（report/record/ledger）访问令牌：按工单 id + 站点签发，前端拼到报告链接上。
    // 站点独立编号后不同站点可能有相同 order_code，必须按 id 精确定位，防止串站点。
    if (function_exists('link_token_make') && (int) ($row['site_id'] ?? 0) > 0) {
        $out['st'] = link_token_make('wo', (string) $out['id'], (int) $row['site_id']);
    }
    return $out;
}

/** 检验结果行输出 */
function result_row($row)
{
    return [
        'orderCode'              => $row['r_order_code'] ?? null,
        'tightnessPress'         => $row['r_tightness_press'] ?? null,
        'setPress'               => $row['r_set_press'] ?? null,
        'testMedia'              => $row['r_test_media'] ?? null,
        'testTemprature'         => $row['r_test_temprature'] ?? null,
        'parity'                 => $row['r_parity'] ?? null,
        'visualExamination'      => $row['r_visual_examination'] ?? null,
        'disassemblyInspection'  => $row['r_disassembly_inspection'] ?? null,
        'note'                   => $row['r_note'] ?? null,
        'pressureGaugeNum'       => $row['r_pressure_gauge_num'] ?? null,
        'pressureGaugeLifespan'  => $row['r_pressure_gauge_lifespan'] ?? null,
        'pressureGaugeNum2'      => $row['r_pressure_gauge_num2'] ?? null,
        'pressureGaugeLifespan2' => $row['r_pressure_gauge_lifespan2'] ?? null,
        'pressureGaugeAccuracy'  => $row['r_pressure_gauge_accuracy'] ?? null,
        'pressureGaugeRange'     => $row['r_pressure_gauge_range'] ?? null,
        'deviceModel'            => $row['r_device_model'] ?? null,
        'deviceSn'               => $row['r_device_sn'] ?? null,
        'testingPressure1'       => $row['r_testing_pressure1'] ?? null,
        'testingPressure2'       => $row['r_testing_pressure2'] ?? null,
        'testingPressure3'       => $row['r_testing_pressure3'] ?? null,
        'testStatus'             => $row['r_test_status'] ?? null,
        'maintenanceInfo'        => $row['r_maintenance_info'] ?? null,
        'leakRate'               => $row['r_leak_rate'] ?? null,
        'execStandard'           => $row['r_exec_standard'] ?? null,
        'curveData1'             => $row['r_curve_data1'] ?? null,
        'curveData2'             => $row['r_curve_data2'] ?? null,
        'curveData3'             => $row['r_curve_data3'] ?? null,
        'curveDuration1'         => $row['r_curve_duration1'] ?? null,
        'curveDuration2'         => $row['r_curve_duration2'] ?? null,
        'curveDuration3'         => $row['r_curve_duration3'] ?? null,
    ];
}

/** 委托单行输出 */
function commission_row($row)
{
    $out = [
        'id'              => (int) $row['id'],
        'code'            => $row['code'],
        'custId'          => $row['cust_id'] ? (int) $row['cust_id'] : null,
        'custName'        => $row['cust_name'],
        'address'         => $row['address'],
        'client'          => $row['client'],
        'clientTel'       => $row['client_tel'],
        'applicant'       => $row['applicant'],
        'custAddress'     => $row['cust_address'],
        'contact'         => $row['contact'],
        'contactTel'      => $row['contact_tel'],
        'examName'        => $row['exam_name'],
        'planReceiverTime'=> $row['plan_receiver_time'],
        'deliverer'       => $row['deliverer'],
        'deliveryTime'    => $row['delivery_time'],
        'status'          => $row['status'],
        'rejectReason'    => $row['reject_reason'],
        'precheck'        => (bool) $row['precheck'],
        'paid'            => (bool) $row['paid'],
        'signed'          => !empty($row['sign_img']),
        'signImg'         => isset($row['sign_img']) ? (string) $row['sign_img'] : '',
        'signTime'        => isset($row['sign_time']) ? (string) $row['sign_time'] : '',
        'serialNo'        => isset($row['serial_no']) ? (string) $row['serial_no'] : '',
        'createBy'        => $row['create_by'],
        'createTime'      => $row['create_time'],
    ];
    // 公开入口 commission_docx.php 访问令牌：按委托单 id + 站点签发
    if (function_exists('link_token_make') && (int) ($row['site_id'] ?? 0) > 0) {
        $out['st'] = link_token_make('co', (string) $out['id'], (int) $row['site_id']);
    }
    return $out;
}

/** 委托单详情：带安全阀清单 */
function commission_with_valves($row)
{
    $out = commission_row($row);
    // 关联工单取每台阀门的校验编号/校验编号2/SN/sn_code 与校验状态（workorder.valve_id 关联）
    $valves = q_all(
        'SELECT cv.*, w.id AS wo_id, w.order_code AS wo_order_code, w.order_code2 AS wo_order_code2,
                w.sn AS wo_sn, w.sn_code AS wo_sn_code, w.status AS wo_status
         FROM commission_valve cv
         LEFT JOIN workorder w ON w.valve_id = cv.id AND w.is_del = 0
         WHERE cv.commission_id = ?',
        [$row['id']]
    );
    $out['valves'] = array_map('valve_row', $valves);
    foreach ($out['valves'] as $i => $v) {
        $src = $valves[$i];
        $out['valves'][$i]['woId'] = isset($src['wo_id']) ? (int) $src['wo_id'] : 0;
        $out['valves'][$i]['orderCode'] = isset($src['wo_order_code']) ? (string) $src['wo_order_code'] : '';
        $out['valves'][$i]['orderCode2'] = isset($src['wo_order_code2']) ? (string) $src['wo_order_code2'] : '';
        $out['valves'][$i]['sn'] = isset($src['wo_sn']) ? (string) $src['wo_sn'] : '';
        $out['valves'][$i]['snCode'] = isset($src['wo_sn_code']) ? (string) $src['wo_sn_code'] : '';
        $out['valves'][$i]['checkStatus'] = isset($src['wo_status']) ? (string) $src['wo_status'] : '';
    }
    return $out;
}
