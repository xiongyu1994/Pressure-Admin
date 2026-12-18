<?php
/** C端（校验设备操作员）接口：登录 / 任务列表 / 领取 / 上传校验结果
 *
 *  账号来源两处：
 *  - c_user 表（设备操作员专用账号），token 存 c_user.login_token
 *  - sys_user 表中身份为「检验员/检验人员」的 B 端账号也可登录（回退），token 存 sys_user.login_token
 *    （current_cuser 按 token 先查 c_user、再查 sys_user，返回结构归一化，业务无感知）
 *  - 路由需在 index.php 中将 needAuth 置 false，由本文件 current_cuser() 自行鉴权
 *  - 任务 = workorder 中 status IN (wait, inspection) 的数据（后台待检验 + 检验中）
 */

const C_TOKEN_TTL     = 7 * 86400;   // token 有效期 7 天
const C_MAX_FAIL      = 5;           // 连续密码错误上限
const C_LOCK_SECONDS  = 600;         // 锁定时长（秒）

// 允许登录 C 端的 B 端身份（校验人员/检验员，sys_user.identity）
const B_INSPECTOR_IDENTITIES = "('检验员','检验人员')";

/** 获取当前 C 端登录用户（token 只查 c_user 表） */
function current_cuser($required = true)
{
    $token = '';
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        if (preg_match('/Bearer\s+(\S+)/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
            $token = $m[1];
        }
    }
    if (!$token && !empty($_SERVER['HTTP_TOKEN'])) {
        $token = trim($_SERVER['HTTP_TOKEN']);
    }
    if (!$token) {
        $t = param('token', '');
        if ($t) $token = $t;
    }

    if (!$token) {
        if ($required) err('未登录或登录已过期', 401);
        return null;
    }

    $user = q_one('SELECT * FROM c_user WHERE login_token = ? AND is_del = 0 AND status = 1', [$token]);
    if ($user && (int) $user['token_expire'] >= time()) {
        // 滑动续期：token 仍在被使用（每次请求都会走到这里），剩余有效期不足一半就自动续满。
        // 正常使用的客户端不会因 token 过期收到 401——只有主动退出、长期不操作（超过整段有效期）
        // 或被其他设备重新登录挤掉线才会失效。
        if ((int) $user['token_expire'] - time() < C_TOKEN_TTL / 2) {
            q_update('c_user', ['token_expire' => time() + C_TOKEN_TTL], 'id = ?', [$user['id']]);
        }
        unset($user['password']);
        return $user;
    }

    // 回退：B 端检验人员账号（sys_user）也可能登录 C 端。
    // C 端 token 存在独立的 c_login_token 列（登录时不覆盖 B 端 login_token），
    // 同一账号可以同时在线两端互不踢下线。
    $su = q_one(
        'SELECT * FROM sys_user WHERE c_login_token = ? AND is_del = 0 AND status = 1 AND identity IN ' . B_INSPECTOR_IDENTITIES,
        [$token]
    );
    if ($su && (int) $su['c_token_expire'] >= time()) {
        // 滑动续期：与 c_user 同规则，B 端检验人员账号在 C 端活跃使用也不会因过期掉线
        if ((int) $su['c_token_expire'] - time() < C_TOKEN_TTL / 2) {
            q_update('sys_user', ['c_token_expire' => time() + C_TOKEN_TTL], 'id = ?', [$su['id']]);
        }
        // 归一化成 c_user 的返回结构（B 端账号无设备绑定，device_sn 置空）
        return [
            'id'          => (int) $su['id'],
            'account'     => $su['account'],
            'name'        => $su['name'],
            'device_sn'   => '',
            'site_id'     => (int) $su['site_id'],
            'from_sys'    => true,
        ];
    }

    if ($required) err('登录已过期，请重新登录', 401);
    return null;
}

/** GET /c/login/nonce —— C 端登录密码加密用的挑战值（短时效签名） */
function api_c_login_nonce()
{
    ok(['nonce' => make_login_nonce()]);
}

/** POST /c/login {account, password, nonce?, deviceSn?} */
function api_c_login()
{
    $account  = trim((string) param('account', ''));
    $password = (string) param('password', '');
    $nonce    = (string) param('nonce', '');
    $deviceSn = trim((string) param('deviceSn', ''));

    if ($account === '' || $password === '') err('请输入账号和密码');

    $user = q_one('SELECT * FROM c_user WHERE account = ? AND is_del = 0', [$account]);

    // C 端账号不存在时，回退尝试 B 端检验人员账号（sys_user，身份=检验员/检验人员）。
    // 命中即发 token 走 C 端流程；密码/状态不对则继续走下方 c_user 的报错逻辑。
    if (!$user) {
        $su = q_one(
            'SELECT * FROM sys_user WHERE account = ? AND is_del = 0 AND identity IN ' . B_INSPECTOR_IDENTITIES,
            [$account]
        );
        if ($su && check_login_password($password, $su['password'], $nonce)) {
            if ((int) $su['status'] !== 1) err('账号已被停用，请联系管理员');
            $token = generate_token();
            // C 端 token 写独立列，不覆盖 B 端 login_token —— 同一账号可两端同时在线
            q_update('sys_user', [
                'c_login_token'  => $token,
                'c_token_expire' => time() + C_TOKEN_TTL,
                'last_time'      => date('Y-m-d H:i:s'),
                'last_ip'        => $_SERVER['REMOTE_ADDR'] ?? '',
            ], 'id = ?', [$su['id']]);
            ok([
                'token'     => $token,
                'expiresIn' => C_TOKEN_TTL,
                'id'        => (int) $su['id'],
                'name'      => $su['name'],
                'account'   => $su['account'],
                'deviceSn'  => '',
                'siteId'    => (int) $su['site_id'],
            ]);
        }
    }

    // 锁定检查
    if ($user && (int) $user['fail_count'] >= C_MAX_FAIL && (int) $user['lock_until'] > time()) {
        $left = (int) ceil(((int) $user['lock_until'] - time()) / 60);
        err('密码错误次数过多，账号已锁定，请 ' . $left . ' 分钟后再试');
    }

    if (!$user || !check_login_password($password, $user['password'], $nonce)) {
        if ($user) {
            $fail = (int) $user['fail_count'] + 1;
            $upd = ['fail_count' => $fail];
            if ($fail >= C_MAX_FAIL) {
                $upd['lock_until'] = time() + C_LOCK_SECONDS;
                $upd['fail_count'] = 0; // 锁定期满后重新计数
                q_update('c_user', $upd, 'id = ?', [$user['id']]);
                err('密码错误次数过多，账号已锁定 10 分钟');
            }
            q_update('c_user', $upd, 'id = ?', [$user['id']]);
        }
        err('账号或密码错误');
    }

    if ((int) $user['status'] !== 1) err('账号已被停用，请联系管理员');

    // 绑定了设备编号时校验一致性（两者都传才强校验）
    if ($user['device_sn'] !== '' && $deviceSn !== '' && $user['device_sn'] !== $deviceSn) {
        err('设备编号与账号绑定不一致');
    }

    $token = generate_token();
    q_update('c_user', [
        'login_token'  => $token,
        'token_expire' => time() + C_TOKEN_TTL,
        'fail_count'   => 0,
        'lock_until'   => 0,
        'last_time'    => date('Y-m-d H:i:s'),
        'last_ip'      => $_SERVER['REMOTE_ADDR'] ?? '',
    ], 'id = ?', [$user['id']]);

    ok([
        'token'     => $token,
        'expiresIn' => C_TOKEN_TTL,
        'id'        => (int) $user['id'],
        'name'      => $user['name'],
        'account'   => $user['account'],
        'deviceSn'  => $user['device_sn'],
        'siteId'    => (int) $user['site_id'],
    ]);
}

/** POST /c/logout */
function api_c_logout()
{
    $user = current_cuser(false);
    if ($user) {
        if (!empty($user['from_sys'])) {
            // B 端检验人员账号：清独立的 C 端 token 列（不影响 B 端登录态）
            q_update('sys_user', ['c_login_token' => '', 'c_token_expire' => 0], 'id = ?', [$user['id']]);
        } else {
            q_update('c_user', ['login_token' => '', 'token_expire' => 0], 'id = ?', [$user['id']]);
        }
    }
    ok(null);
}

/** GET /c/task/list?custName=&idNo=&orderCode=&page=&limit=
 *  任务列表 = 后台「待检验 + 检验中」工单（只读视图） */
function api_c_task_list()
{
    $cuser = current_cuser();
    $sid   = c_require_site($cuser);
    [$page, $limit, $offset] = page_params();

    // 站点隔离：只下发本操作员所属站点的任务
    $where = "w.is_del = 0 AND w.status IN ('wait','inspection') AND w.site_id = $sid";
    $params = [];

    $custName = trim((string) param('custName', ''));
    if ($custName !== '') {
        $where .= ' AND w.cust_name LIKE ?';
        $params[] = "%$custName%";
    }
    $idNo = trim((string) param('idNo', ''));
    if ($idNo !== '') {
        $where .= ' AND w.id_no LIKE ?';
        $params[] = "%$idNo%";
    }
    $orderCode = trim((string) param('orderCode', ''));
    if ($orderCode !== '') {
        $where .= ' AND w.order_code LIKE ?';
        $params[] = "%$orderCode%";
    }

    $total = q_scalar("SELECT COUNT(*) FROM workorder w WHERE $where", $params);
    $rows = q_all(
        "SELECT w.* FROM workorder w WHERE $where ORDER BY w.order_code DESC LIMIT $limit OFFSET $offset",
        $params
    );

    // 精简输出（与校验设备软件任务列表列一致）
    $list = array_map(function ($w) {
        return [
            'id'              => (int) $w['id'],
            'orderCode'       => $w['order_code'],
            'status'          => $w['status'],
            'custName'        => $w['cust_name'],
            'vavleModel'      => $w['vavle_model'],
            'vavleType'       => $w['vavle_type'],
            'equipType'       => $w['equip_type'],          // 设备类型（基本信息面板展示）
            'protectedEquipType' => $w['protected_equip_type'], // 被保护设备种类（C 端结论区自动选中对应单选）
            'setPress'        => $w['set_press'],
            'tightnessPress'  => $w['tightness_press'],
            'diameterNominal' => $w['diameter_nominal'],
            'seatSize'        => $w['seat_size'],
            'workingPress'    => $w['working_press'],
            'workingMedia'    => $w['working_media'],       // 工作介质（C 端评论表单「校验介质」默认带出）
            'workingTemp'     => $w['working_temp'],        // 工作温度（C 端评论表单「温度」默认带出）
            'pressNominal'    => $w['press_nominal'],       // 公称压力（基本信息面板展示）
            'pressClassRangeMin' => $w['press_class_range_min'], // 压力级别范围起（校验设备自动量程选档用）
            'pressClassRangeMax' => $w['press_class_range_max'], // 压力级别范围止
            'manuNo'          => $w['manu_no'],
            'licenseNo'       => $w['license_no'],          // 制造许可证编号（基本信息面板展示）
            'manufacturer'    => $w['manufacturer'],        // 制造单位（基本信息面板展示）
            'idNo'            => $w['id_no'],
            'inspector'       => $w['inspector'],
        ];
    }, $rows);

    ok(page_data($list, $total, $page, $limit));
}

/** GET /c/task/detail?id= 单条任务完整信息（仅待检验/检验中可见） */
function api_c_task_detail()
{
    $sid = c_require_site(current_cuser());
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');
    $row = q_one(
        workorder_select_sql() . "WHERE w.id = ? AND w.is_del = 0 AND w.status IN ('wait','inspection') AND w.site_id = ?",
        [$id, $sid]
    );
    if (!$row) err('任务不存在或不可校验');
    $out = workorder_row($row);
    unset($out['result']); // 未出结果，剔除
    ok($out);
}

/** POST /c/task/claim {id} 开始整定：wait → inspection。
 *  同一站点的校验员共享待办任务：谁先提交，报告签名就是谁的。
 *  因此领取阶段不再把 inspector 写成领取人（inspector 只在提交结果时写实际提交人），
 *  也不允许「他人已领取」把别的校验员挡在外面。 */
function api_c_task_claim()
{
    $cuser = current_cuser();
    $sid   = c_require_site($cuser);
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');

    $row = q_one('SELECT id, status, order_code FROM workorder WHERE id = ? AND is_del = 0 AND site_id = ?', [$id, $sid]);
    if (!$row) err('任务不存在');

    if ($row['status'] === 'wait') {
        q_update('workorder', [
            'status'      => 'inspection',
            'update_time' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$id]);
        ok(['orderCode' => $row['order_code'], 'status' => 'inspection']);
    }

    // 已是检验中：同站点任何校验员都可以继续检测，不按领取人拦截
    if ($row['status'] === 'inspection') {
        ok(['orderCode' => $row['order_code'], 'status' => 'inspection']);
    }

    err('仅待检验状态的任务可以领取');
}

/** POST /c/task/reject {id, reason} 退回任务：待检验/检验中 → rejected，记录退回原因（B 端校验退回页可见，可重新提交回待检验） */
function api_c_task_reject()
{
    $cuser = current_cuser();
    $sid   = c_require_site($cuser);
    $id = (int) param('id', 0);
    $reason = trim((string) param('reason', ''));
    if (!$id) err('缺少参数 id');
    if ($reason === '') err('请填写退回原因');

    $row = q_one('SELECT id, status, inspector, order_code FROM workorder WHERE id = ? AND is_del = 0 AND site_id = ?', [$id, $sid]);
    if (!$row) err('任务不存在');
    if (!in_array($row['status'], ['wait', 'inspection'], true)) err('仅「待检验/检验中」状态的任务可以退回');
    // 同站点校验员共享未提交任务，任何一人都可以退回（仅提交后 inspector 才归提交人所有）

    q_update('workorder', [
        'status'        => 'rejected',
        'reject_reason' => $reason,
        'update_time'   => date('Y-m-d H:i:s'),
    ], 'id = ?', [$id]);
    ok(['orderCode' => $row['order_code'], 'status' => 'rejected']);
}

/** POST /c/task/result {id, testStatus, testingPressure1..3, ...} 上传校验结果，进入后台待审核 */
function api_c_task_result()
{
    $cuser = current_cuser();
    $sid   = c_require_site($cuser);
    $id = (int) param('id', 0);
    if (!$id) err('缺少参数 id');

    $row = q_one('SELECT * FROM workorder WHERE id = ? AND is_del = 0 AND site_id = ?', [$id, $sid]);
    if (!$row) err('任务不存在');
    if ($row['status'] !== 'inspection') err('仅检验中的任务可以上传结果');
    // 同站点校验员共享未提交任务，谁先提交就算谁的成果；inspector 在下方写成实际提交人。

    $in = input();
    $resultFields = [
        'tightness_press', 'set_press', 'test_media', 'test_temprature',
        'parity', 'visual_examination', 'disassembly_inspection', 'note',
        'pressure_gauge_num', 'pressure_gauge_lifespan', 'pressure_gauge_num2',
        'pressure_gauge_lifespan2', 'pressure_gauge_accuracy', 'pressure_gauge_range',
        'device_model', 'device_sn', 'testing_pressure1', 'testing_pressure2',
        'testing_pressure3', 'test_status', 'leak_rate',
        'exec_standard',
        'maintenance_info', 'curve_data1', 'curve_data2', 'curve_data3',
        'curve_duration1', 'curve_duration2', 'curve_duration3',
    ];

    $data = [];
    foreach ($resultFields as $snake) {
        $camel = lcfirst(str_replace('_', '', ucwords($snake, '_')));
        if (isset($in[$camel])) $data[$snake] = $in[$camel];
        elseif (isset($in[$snake])) $data[$snake] = $in[$snake];
    }
    if (empty($data['test_status'])) err('请上传校验结果（合格/不合格）');
    if (!in_array($data['test_status'], ['合格', '不合格'], true)) err('校验结果只能是 合格 或 不合格');

    // 校验设备编号：未传时回填 C 端账号绑定的设备编号
    if (empty($data['device_sn'])) {
        $data['device_sn'] = $cuser['device_sn'];
    }

    $data['workorder_id'] = $id;
    $data['order_code'] = $row['order_code'];

    db()->beginTransaction();
    try {
        // 先抢提交权：只有仍为 inspection 的任务能提交，先到先得。
        // inspector / inspector_time 在这一刻才写实际提交人，报告与记录报告的校验员签名据此取图。
        // 两人同时点存盘时，后到者受影响行数为 0，直接提示已被提交，避免覆盖前一人的结果与签名。
        $now = date('Y-m-d H:i:s');
        $won = q_update('workorder', [
            'status'         => 'audit',
            'inspector'      => $cuser['name'],
            'inspector_time' => $now,
            'update_time'    => $now,
        ], 'id = ? AND status = ? AND is_del = 0 AND site_id = ?', [$id, 'inspection', $sid]);
        if ($won < 1) {
            db()->rollBack();
            err('该任务已被其他校验员提交');
        }

        $exists = q_scalar('SELECT id FROM workorder_result WHERE workorder_id = ?', [$id]);
        if ($exists) {
            unset($data['workorder_id']);
            q_update('workorder_result', $data, 'workorder_id = ?', [$id]);
        } else {
            q_insert('workorder_result', $data);
        }
        db()->commit();
    } catch (Exception $e) {
        db()->rollBack();
        throw $e;
    }

    // 报告链接（扫码/浏览器打开即 PDF 预览；地址取服务端局域网 IP，保证手机扫码可达）
    // 带站点令牌：站点独立编号后同一 code 可能属于不同站点，扫码必须按 id+site 精确定位
    $apiBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/inspection-api/index.php')), '/');
    $reportUrl = 'http://' . report_server_ip() . $apiBase . '/report.php?code=' . urlencode($row['order_code'])
        . '&st=' . urlencode(link_token_make('wo', (string) $id, (int) $row['site_id']));

    // 校验记录 docx：提交结果时同步生成（B 端已完成列表可下载 record.php?code=）。
    // 生成失败只记日志、不影响存盘；B 端下载时若缺失会现场再生成。
    try {
        require_once __DIR__ . '/../lib/record_docx.php';
        $woFull = q_one('SELECT * FROM workorder WHERE id = ?', [$id]);
        $resFull = q_one('SELECT * FROM workorder_result WHERE workorder_id = ?', [$id]);
        if ($woFull && $resFull) generate_record_docx_cached($woFull, $resFull);
    } catch (Exception $e) { /* 忽略：下载时可现场生成 */ }

    ok(['orderCode' => $row['order_code'], 'status' => 'audit', 'reportUrl' => $reportUrl]);
}

/** 报告链接主机：优先 SIGN_BASE_URL 的公网主机，否则沿用原局域网 IPv4 逻辑 */
function report_server_ip()
{
    if (defined('SIGN_BASE_URL') && SIGN_BASE_URL) {
        $host = parse_url(SIGN_BASE_URL, PHP_URL_HOST);
        if ($host) return $host;
    }
    $sa = isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : '';
    if (!empty($sa) && $sa !== '127.0.0.1' && $sa !== '::1') return $sa;
    $host = gethostname();
    $h = gethostbyname($host);
    if ($h !== $host && $h !== '0.0.0.0' && filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $h;
    return $sa !== '' ? $sa : $h;
}

/** GET /c/task/done 当前操作员已完成（结果已提交，工单离开待检验/检验中）的工单数量 */
function api_c_task_done()
{
    $cuser = current_cuser();
    $sid   = c_require_site($cuser);
    $cnt = q_scalar(
        "SELECT COUNT(*) FROM workorder WHERE is_del = 0 AND inspector = ? AND status NOT IN ('wait','inspection') AND site_id = ?",
        [$cuser['name'], $sid]
    );
    ok(['doneCount' => (int) $cnt]);
}

/**
 * GET /c/history/list?orderCode=&custName=&dateStart=&dateEnd=&page=&limit=
 * 历史校验记录（「校验记录预览」弹窗用）：只取已出结果（workorder_result 有记录）的工单，
 * 按校验时间倒序 —— 调用方默认取第一条即「最近一次校验记录」。
 * dateStart/dateEnd 按校验日期（workorder.inspector_time，缺省回退结果提交时间）过滤，格式 Y-m-d。
 * custName 按使用单位模糊过滤（下拉远程搜索）；orderCode 按校验编号模糊过滤。
 * page/limit 分页（page 从 1 开始），total 为过滤后的真实总数，供下拉判断「加载更多」。
 * 返回 { list: [ { id, orderCode, inspectorTime, 设备信息…, curves:[{no,peak,points}] } ], total, page, limit }
 */
function api_c_history_list()
{
    $sid = c_require_site(current_cuser());

    [$page, $limit, $offset] = page_params();
    if ($limit < 1) $limit = 20;
    if ($limit > 100) $limit = 100;

    // 站点隔离：只查本站点工单的历史校验记录
    $where  = 'w.is_del = 0 AND r.id IS NOT NULL AND w.site_id = ?';
    $params = [$sid];

    $orderCode = trim((string) param('orderCode', ''));
    if ($orderCode !== '') {
        $where .= ' AND w.order_code LIKE ?';
        $params[] = "%$orderCode%";
    }

    // 使用单位模糊过滤
    $custName = trim((string) param('custName', ''));
    if ($custName !== '') {
        $where .= ' AND w.cust_name LIKE ?';
        $params[] = "%$custName%";
    }

    // 下拉远程搜索关键字：校验编号 OR 使用单位（任一命中即可）
    $keyword = trim((string) param('keyword', ''));
    if ($keyword !== '') {
        $where .= ' AND (w.order_code LIKE ? OR w.cust_name LIKE ?)';
        $params[] = "%$keyword%";
        $params[] = "%$keyword%";
    }

    $dateStart = trim((string) param('dateStart', ''));
    $dateEnd   = trim((string) param('dateEnd', ''));
    if ($dateStart !== '') {
        $where .= ' AND COALESCE(w.inspector_time, r.create_time) >= ?';
        $params[] = $dateStart . ' 00:00:00';
    }
    if ($dateEnd !== '') {
        $where .= ' AND COALESCE(w.inspector_time, r.create_time) <= ?';
        $params[] = $dateEnd . ' 23:59:59';
    }

    // 真实总数（分页用）：基于同一套 JOIN/WHERE，统计满足过滤条件的工单数
    $total = (int) q_scalar(
        'SELECT COUNT(*) FROM workorder w LEFT JOIN workorder_result r ON r.workorder_id = w.id ' . "WHERE $where",
        $params
    );

    $rows = q_all(
        workorder_select_sql() . "WHERE $where ORDER BY COALESCE(w.inspector_time, r.create_time) DESC, w.id DESC LIMIT $limit OFFSET $offset",
        $params
    );

    // 报告地址（二维码 / 打标数据用）：http://<服务器IP>/inspection-api/report.php?code=<检验编号>
    $apiBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/inspection-api/index.php')), '/');

    $list = [];
    foreach ($rows as $row) {
        $w = workorder_row($row);
        $r = isset($w['result']) ? $w['result'] : [];

        // 三次定压记录曲线：curveData1..3 是 JSON 数值数组（C 端存盘时写入）
        $curves = [];
        for ($n = 1; $n <= 3; $n++) {
            $raw = isset($r['curveData' . $n]) ? (string) $r['curveData' . $n] : '';
            if ($raw === '') continue;
            $points = json_decode($raw, true);
            if (!is_array($points) || !$points) continue;
            // 峰值优先取 testing_pressureN（存盘时按抓取记录写入），缺失时取曲线最大值
            $tp = isset($r['testingPressure' . $n]) ? $r['testingPressure' . $n] : null;
            $peak = ($tp !== null && $tp !== '') ? (float) $tp : (float) max($points);
            // 曲线时长（秒）：X 轴按「时间(s)」展示；历史旧数据未存时长时为 null（前端按默认值兜底）
            $dur = isset($r['curveDuration' . $n]) && $r['curveDuration' . $n] !== null && $r['curveDuration' . $n] !== ''
                ? (float) $r['curveDuration' . $n] : null;
            $curves[] = ['no' => $n, 'peak' => $peak, 'points' => array_values($points), 'dur' => $dur];
        }

        $list[] = [
            'id'                 => (int) $w['id'],
            'orderCode'          => (string) $w['orderCode'],
            'inspectorTime'      => (string) ($w['inspectorTime'] ?: ''),
            'inspector'          => (string) $w['inspector'],
            'custName'           => (string) $w['custName'],
            'equipType'          => (string) ($w['equipType'] ?? ''),
            'vavleType'          => (string) ($w['vavleType'] ?? ''),
            'vavleModel'         => (string) ($w['vavleModel'] ?? ''),
            'workingPress'       => $w['workingPress'] ?? null,
            'setPress'           => $w['setPress'] ?? null,
            'tightnessPress'     => $w['tightnessPress'] ?? null,
            'manufacturer'       => (string) ($w['manufacturer'] ?? ''),
            'workingMedia'       => (string) ($w['workingMedia'] ?? ''),
            'pressClassRangeMin' => $w['pressClassRangeMin'] ?? null,
            'pressClassRangeMax' => $w['pressClassRangeMax'] ?? null,
            'testMedia'          => (string) ($r['testMedia'] ?? ''),
            'execStandard'       => (string) ($r['execStandard'] ?? ''),
            'testStatus'         => (string) ($r['testStatus'] ?? ''),
            'maintenanceInfo'    => (string) ($r['maintenanceInfo'] ?? ''),
            'note'               => (string) ($r['note'] ?? ''),
            'manuNo'             => (string) ($w['manuNo'] ?? ''),
            'periodYears'        => (int) ($w['periodYears'] ?? 1),
            'diameterNominal'    => $w['diameterNominal'] ?? null,
            'reportUrl'          => 'http://' . report_server_ip() . $apiBase . '/report.php?code=' . urlencode($w['orderCode'])
                . (isset($w['st']) ? '&st=' . urlencode($w['st']) : ''),
            'curves'             => $curves,
        ];
    }

    ok(page_data($list, $total, $page, $limit));
}
