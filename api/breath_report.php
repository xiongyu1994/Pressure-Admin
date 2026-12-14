<?php
/** 呼吸阀调校报告 —— 公开查看 / 下载入口
 *
 *  入口（与 index.php 平级，部署在 /inspection-api/breath_report.php）：
 *    breath_report.php?id={记录ID}&st={站点令牌}              → 扫码/点击打开报告原件（docx 转 PDF 在线预览）
 *    breath_report.php?id={记录ID}&st={站点令牌}&fmt=pdf      → 直接输出 PDF（供预览页 iframe 内嵌）
 *    breath_report.php?id={记录ID}&st={站点令牌}&qr=1         → 返回该报告链接的二维码 PNG（同 C 端 report.php?qr=1）
 *    breath_report.php?id={记录ID}&st={站点令牌}&fmt=docx     → 下载填充后的 docx
 *
 *  令牌 st 由列表接口 breath_row_out() 用 link_token_make('br', id, siteId) 签发，
 *  验签后按「记录ID + 站点ID」精确定位，猜 id / 伪造令牌一律拒绝（跨站点不可读）。
 *  docx 若尚未生成或文件缺失，现场调用 build_breath_valve_docx() 生成；
 *  PDF 由 docx 经 WPS/Word（Windows 队列 worker）或 LibreOffice（Linux）转换并缓存，
 *  与 C 端校验报告同一套机制，扫码看到的是保留模板表格与签名的报告原件。
 */

error_reporting(E_ERROR | E_PARSE);
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Token, X-Upload-Key');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
require __DIR__ . '/config.php';
require __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/link_token.php';
require_once __DIR__ . '/lib/breath_valve_docx.php';
require_once __DIR__ . '/lib/phpqrcode.php';
// Linux 云端用 LibreOffice 转 PDF；本地 Windows 副本可能没有该文件，转换走队列 worker
if (is_file(__DIR__ . '/lib/office_to_pdf.php')) require_once __DIR__ . '/lib/office_to_pdf.php';

// 与 B 端后台管理系统（index.html）完全一致：只用 SVG 矢量图标，
// 标签页 16×16 尺寸下清晰；不再叠加 PNG，避免浏览器选中位图后缩小发糊/裁切。
const FAVICON_LINKS = '<link rel="icon" type="image/svg+xml" href="favicon.svg">';

function html_error($msg)
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh"><head><meta charset="utf-8"><title>呼吸阀报告</title>'
        . FAVICON_LINKS
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<style>body{font-family:sans-serif;background:#f5f6f8;display:flex;justify-content:center;align-items:center;height:100vh;margin:0}'
        . '.box{background:#fff;padding:40px 48px;border-radius:10px;box-shadow:0 4px 20px rgba(0,0,0,.08);text-align:center;color:#555}'
        . 'h2{margin:0 0 12px;color:#d03050;font-size:18px}p{margin:0;font-size:14px}</style></head>'
        . '<body><div class="box"><h2>无法查看报告</h2><p>' . htmlspecialchars($msg) . '</p></div></body></html>';
    exit;
}

/** 按 id + 站点令牌精确定位记录 */
function find_report()
{
    $id = (int) ($_GET['id'] ?? 0);
    $st = trim((string) ($_GET['st'] ?? ''));
    if ($id <= 0) html_error('缺少报告记录参数');
    if ($st === '') html_error('访问令牌缺失，请从系统内重新打开报告链接');
    $t = link_token_one_id($st, 'br');
    if (!$t) html_error('访问令牌无效，请从系统内重新打开报告链接');
    if ($t['id'] !== $id) html_error('报告记录与令牌不匹配');
    $row = q_one(
        'SELECT r.*, s.name AS site_name FROM breath_report r LEFT JOIN site s ON s.id = r.site_id WHERE r.id = ? AND r.site_id = ? AND r.is_del = 0 LIMIT 1',
        [$t['id'], $t['site_id']]
    );
    if (!$row) html_error('报告不存在或已被删除');
    return $row;
}

/** 二维码内容里的报告基地址：与 C 端 report.php 一致，手机可访问 */
function breath_report_base_url()
{
    if (defined('SIGN_BASE_URL') && SIGN_BASE_URL) {
        return rtrim(SIGN_BASE_URL, '/');
    }
    $ip = (!empty($_SERVER['SERVER_ADDR']) && $_SERVER['SERVER_ADDR'] !== '127.0.0.1' && $_SERVER['SERVER_ADDR'] !== '::1')
        ? $_SERVER['SERVER_ADDR']
        : gethostbyname(gethostname());
    $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/inspection-api/breath_report.php')), '/');
    return 'http://' . $ip . $base;
}

/** 报告链接：记录 id + 站点令牌，扫码后精确打开本站该报告原件 */
function breath_report_link($row)
{
    return breath_report_base_url() . '/breath_report.php?id=' . (int) $row['id']
        . '&st=' . urlencode(link_token_make('br', (string) $row['id'], (int) $row['site_id']));
}

/** 取生成好的 docx 绝对路径；缺失则现场生成（不入库，仅本次输出） */
function resolve_docx($row)
{
    $siteId = (int) $row['site_id'];
    $rel = (string) ($row['docx_path'] ?? '');
    if ($rel !== '') {
        $abs = dirname(__DIR__) . '/' . ltrim($rel, '/');
        if (is_file($abs)) return $abs;
    }
    $data = json_decode($row['data'], true) ?: [];
    return build_breath_valve_docx($data, $siteId);
}

/** PDF 缓存路径：与 docx 同站点目录，uploads/report/breath/s{siteId}/br{id}.pdf */
function breath_pdf_path($row)
{
    return __DIR__ . '/uploads/report/breath/s' . (int) $row['site_id'] . '/br' . (int) $row['id'] . '.pdf';
}

/** Windows 下确保共用 PDF worker 心跳正常（僵死时拉起已注册的计划任务） */
function breath_ensure_pdf_worker()
{
    $queueDir = __DIR__ . '/uploads/report/_queue';
    $lock = $queueDir . '/_worker.lock';
    if (is_file($lock) && time() - @filemtime($lock) <= 120) return true;
    unset($out, $rc);
    @exec('schtasks /Run /TN "InspectionPdfWorker" 2>&1', $out, $rc);
    return $rc === 0;
}

/** 把 docx 转成 PDF 原件并缓存；成功返回 true */
function breath_generate_pdf($row, $pdfPath)
{
    $docx = resolve_docx($row);
    if ($docx === '' || !is_file($docx)) return false;
    // PDF 已存在且不比 docx 旧：直接用缓存
    if (is_file($pdfPath) && @filemtime($pdfPath) >= @filemtime($docx)) return true;
    @mkdir(dirname($pdfPath), 0777, true);

    $isWindows = function_exists('office_to_pdf_is_windows')
        ? office_to_pdf_is_windows()
        : (DIRECTORY_SEPARATOR === '\\');

    // 用临时副本交给转换：共用 worker 成功后会删除源 docx，不能直接喂正式缓存
    $tmpDocx = dirname($docx) . '/_tmp_breath_pdf_' . md5(uniqid('', true)) . '.docx';
    if (!@copy($docx, $tmpDocx)) return false;

    if (!$isWindows) {
        $ok = function_exists('office_to_pdf') ? office_to_pdf($tmpDocx, $pdfPath, '呼吸阀调校报告') : false;
        @unlink($tmpDocx);
        return $ok;
    }

    // Windows：写 job 到与 C 端共用的队列，常驻 worker 1~2 秒拾取
    $queueDir = __DIR__ . '/uploads/report/_queue';
    @mkdir($queueDir, 0777, true);
    $jobFile = $queueDir . '/' . md5('br' . (int) $row['id'] . microtime()) . '.job';
    file_put_contents($jobFile, json_encode([
        'docx'  => $tmpDocx,
        'pdf'   => $pdfPath,
        'title' => '呼吸阀调校报告',
    ]));
    breath_ensure_pdf_worker();

    $deadline = time() + 180;
    while (!is_file($pdfPath) && time() < $deadline) sleep(1);
    if (!is_file($pdfPath)) {
        $errFile = $jobFile . '.err';
        $reason = is_file($errFile) ? substr((string) file_get_contents($errFile), 0, 300) : 'worker 未在期限内产出 PDF';
        @unlink($jobFile);
        @unlink($tmpDocx);
        error_log('[breath_report] PDF 转换失败: ' . $reason);
        return false;
    }
    @unlink($jobFile);
    return true;
}

/** 桌面浏览器预览：全屏 iframe 内嵌 PDF（同 C 端 output_pdf_frame）
 *  手机扫码不走这里——直接由微信内置 PDF 查看器打开 PDF 原件，自适应宽度且可翻页。
 */
function breath_output_pdf_frame($pdfUrl)
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="zh"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>呼吸阀调校报告</title>'
        . FAVICON_LINKS
        . '<style>html,body{margin:0;padding:0;height:100%;background:#525659}'
        . 'iframe{position:fixed;inset:0;width:100%;height:100%;border:0}</style>'
        . '</head><body>'
        . '<iframe src="' . htmlspecialchars($pdfUrl, ENT_QUOTES, 'UTF-8') . '" title="呼吸阀调校报告"></iframe>'
        . '</body></html>';
    exit;
}

/** 浏览器直接打开二维码地址时的展示页：带完整 favicon 与中文标题，内嵌大二维码。
 *  <img src="...&qr=1&raw=1"> 仍取纯 PNG，供列表缩略图嵌入使用。
 */
function breath_output_qr_page($row)
{
    $self = 'breath_report.php?id=' . (int) $row['id'] . '&st=' . urlencode($_GET['st']);
    $qrSrc = $self . '&qr=1&raw=1';
    $reportUrl = htmlspecialchars(breath_report_link($row), ENT_QUOTES, 'UTF-8');
    $no = htmlspecialchars((string) ($row['report_no'] ?? ''), ENT_QUOTES, 'UTF-8');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="zh"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>呼吸阀调校报告二维码</title>'
        . FAVICON_LINKS
        . '<style>*{box-sizing:border-box}'
        . 'body{margin:0;min-height:100vh;background:#f5f6f8;color:#303133;display:flex;align-items:center;justify-content:center;padding:24px;'
        . 'font-family:-apple-system,"PingFang SC","Microsoft YaHei",sans-serif}'
        . '.card{background:#fff;border-radius:12px;box-shadow:0 4px 24px rgba(0,0,0,.08);padding:32px 28px;max-width:420px;width:100%;text-align:center}'
        . '.logo{width:44px;height:44px;margin:0 auto 12px;display:block}'
        . 'h1{font-size:19px;margin:0 0 6px;color:#1f2329}'
        . '.sub{font-size:13px;color:#909399;margin:0 0 22px}'
        . '.qr{display:block;width:min(78vw,300px);height:auto;margin:0 auto 16px;border:1px solid #e5e6eb;border-radius:8px;background:#fff}'
        . '.no{font-size:13px;color:#606266;margin:0 0 22px;word-break:break-all}'
        . '.btns{display:flex;gap:12px;justify-content:center;flex-wrap:wrap}'
        . 'a.btn{display:inline-block;padding:10px 22px;border-radius:6px;font-size:14px;text-decoration:none}'
        . '.primary{background:#409eff;color:#fff}.plain{background:#fff;color:#409eff;border:1px solid #dcdfe6}'
        . '</style></head><body><div class="card">'
        . '<img class="logo" src="favicon.svg" alt="">'
        . '<h1>呼吸阀调校报告</h1>'
        . '<p class="sub">手机扫码查看报告原件</p>'
        . '<img class="qr" src="' . htmlspecialchars($qrSrc, ENT_QUOTES, 'UTF-8') . '" alt="报告二维码">'
        . '<p class="no">报告编号：' . $no . '</p>'
        . '<div class="btns">'
        . '<a class="btn primary" href="' . $reportUrl . '" target="_blank">打开报告</a>'
        . '<a class="btn plain" href="' . htmlspecialchars($qrSrc, ENT_QUOTES, 'UTF-8') . '" download="呼吸阀调校报告二维码.png">下载二维码</a>'
        . '</div></div></body></html>';
    exit;
}

$row = find_report();

/* ---------------- 报告二维码（同 C 端 report.php?qr=1） ---------------- */
if (!empty($_GET['qr'])) {
    // raw=1 或非浏览器导航（如 <img src> / curl）→ 纯 PNG；
    // 浏览器直接打开 → 带完整 favicon 的展示页，避免变成默认"图片"图标。
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    $isImage = !empty($_GET['raw']) || strpos($accept, 'text/html') === false;
    if ($isImage) {
        header('Content-Type: image/png');
        header('Cache-Control: no-store');
        QRcode::png(breath_report_link($row), false, QR_ECLEVEL_M, 7, 2);
        exit;
    }
    breath_output_qr_page($row);
}

/* ---------------- 下载 docx ---------------- */
if (isset($_GET['fmt']) && $_GET['fmt'] === 'docx') {
    $abs = resolve_docx($row);
    if ($abs === '' || !is_file($abs)) html_error('报告生成失败，请检查呼吸阀模板文件是否存在');
    $fname = '呼吸阀调校报告_' . (string) $row['report_no'] . '.docx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header("Content-Disposition: attachment; filename=\"breath_report.docx\"; filename*=UTF-8''" . rawurlencode($fname));
    header('Content-Length: ' . filesize($abs));
    header('Cache-Control: no-store');
    readfile($abs);
    // 现场生成的临时文件清理
    if (strpos(basename($abs), '_tmp_breath_') === 0) @unlink($abs);
    exit;
}

/* ---------------- docx → PDF（缓存），扫码看到的是报告原件 ---------------- */
$pdfPath = breath_pdf_path($row);
$pdfReady = breath_generate_pdf($row, $pdfPath);

if (isset($_GET['fmt']) && $_GET['fmt'] === 'pdf') {
    if (!$pdfReady || !is_file($pdfPath)) html_error('报告 PDF 生成失败，请稍后重试');
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="breath_report_' . (int) $row['id'] . '.pdf"');
    header('Content-Length: ' . filesize($pdfPath));
    header('Cache-Control: no-store');
    readfile($pdfPath);
    exit;
}

// 移动端 / fmt=pdf：直接输出 PDF，由微信内置 PDF 查看器自适应显示、可翻页
// （与 C 端校验报告同一分流：iframe 内嵌 PDF 在手机上会显示不全、有横向滚动条）
$mobile = preg_match('/Mobile|Android|iPhone|iPad/i', $_SERVER['HTTP_USER_AGENT'] ?? '');
if (($mobile || (isset($_GET['fmt']) && $_GET['fmt'] === 'pdf')) && $pdfReady && is_file($pdfPath)) {
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="breath_report_' . (int) $row['id'] . '.pdf"');
    header('Content-Length: ' . filesize($pdfPath));
    header('Cache-Control: no-store');
    readfile($pdfPath);
    exit;
}

// 桌面：打开报告原件（iframe 内嵌完整版式，保留模板表格与签名）
if ($pdfReady && is_file($pdfPath)) {
    $pdfUrl = 'breath_report.php?id=' . (int) $row['id'] . '&st=' . urlencode($_GET['st']) . '&fmt=pdf';
    breath_output_pdf_frame($pdfUrl);
}

/* ---------------- 兜底：PDF 转换不可用时的字段预览（仅排查用） ---------------- */
$data = json_decode($row['data'], true) ?: [];
$defs = breath_valve_fields();
$groups = [
    ['基本信息', ['breath_report_no', 'breath_cust_name', 'breath_address', 'breath_contact', 'breath_tel', 'breath_manufacturer']],
    ['阀门信息', ['breath_valve_model', 'breath_dn', 'breath_serial_no', 'breath_location', 'breath_valve_type']],
    ['压力参数', ['breath_req_out_press', 'breath_req_in_press', 'breath_out_press', 'breath_in_press']],
    ['泄漏量', ['breath_out_leak', 'breath_out_leak_test_press', 'breath_in_leak', 'breath_in_leak_test_press']],
    ['日期', ['breath_calib_date', 'breath_next_calib_date', 'breath_inspector_date', 'breath_approver_date']],
];
$e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
$val = function ($k) use ($data) { return isset($data[$k]) ? (string) $data[$k] : ''; };

// 日期归一化展示
$dateKeys = array_flip(['breath_calib_date', 'breath_next_calib_date', 'breath_inspector_date', 'breath_approver_date']);
// 单位展示：压力 KPa、泄漏量 m³/h（若 C 端已带单位则不重复拼接）
$unitMap = [
    'breath_req_out_press' => 'KPa', 'breath_req_in_press' => 'KPa',
    'breath_out_press'     => 'KPa', 'breath_in_press'     => 'KPa',
    'breath_out_leak'      => 'm³/h', 'breath_in_leak'     => 'm³/h',
];
$rowsHtml = '';
foreach ($groups as $g) {
    list($gTitle, $keys) = $g;
    $rowsHtml .= '<tr class="grp"><td colspan="4">' . $e($gTitle) . '</td></tr>';
    for ($i = 0; $i < count($keys); $i += 2) {
        $cells = '';
        for ($j = 0; $j < 2; $j++) {
            $k = isset($keys[$i + $j]) ? $keys[$i + $j] : null;
            if ($k === null) {
                $cells .= '<td class="lbl"></td><td class="val"></td>';
                continue;
            }
            $label = isset($defs[$k]) ? $defs[$k][0] : $k;
            $v = $val($k);
            if (isset($dateKeys[$k]) && $v !== '') $v = function_exists('breath_valve_date') ? breath_valve_date($v) : $v;
            if (isset($unitMap[$k]) && $v !== '') {
                $unit = $unitMap[$k];
                if (!preg_match('/' . preg_quote($unit, '/') . '\s*$/i', $v)) $v .= ' ' . $unit;
            }
            $cells .= '<td class="lbl">' . $e($label) . '</td><td class="val">' . $e($v) . '</td>';
        }
        $rowsHtml .= '<tr>' . $cells . '</tr>';
    }
}

$downloadUrl = 'breath_report.php?id=' . (int) $row['id'] . '&st=' . urlencode($_GET['st']) . '&fmt=docx';
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="zh"><head><meta charset="utf-8"><title>呼吸阀调校报告</title>'
    . FAVICON_LINKS
    . '<meta name="viewport" content="width=device-width,initial-scale=1">'
    . '<style>
      *{box-sizing:border-box}body{font-family:"Microsoft YaHei",sans-serif;background:#eef1f5;margin:0;padding:24px;color:#222}
      .wrap{max-width:900px;margin:0 auto;background:#fff;padding:32px 40px 40px;border-radius:8px;box-shadow:0 4px 24px rgba(0,0,0,.08)}
      h1{text-align:center;font-size:24px;letter-spacing:4px;margin:0 0 8px}
      .no{text-align:right;font-size:14px;color:#444;margin-bottom:16px}
      table{width:100%;border-collapse:collapse;font-size:14px}
      td{border:1px solid #888;padding:9px 12px;line-height:1.5}
      td.lbl{width:16%;background:#f4f6f9;font-weight:600;color:#333;white-space:nowrap}
      td.val{width:34%}
      tr.grp td{background:#e8edf4;font-weight:700;letter-spacing:2px;text-align:center;padding:7px}
      .bar{display:flex;justify-content:flex-end;gap:12px;margin-top:20px}
      .btn{display:inline-block;padding:9px 20px;border-radius:6px;text-decoration:none;font-size:14px}
      .primary{background:#409eff;color:#fff}.primary:hover{background:#337ecc}
      .muted{background:#fff;color:#555;border:1px solid #ccc}.muted:hover{background:#f5f5f5}
      .meta{color:#999;font-size:12px;text-align:center;margin-top:16px}
    </style></head><body><div class="wrap">'
    . '<h1>呼吸阀调校报告</h1>'
    . '<div class="no">报告编号：' . $e($row['report_no']) . '</div>'
    . '<table>' . $rowsHtml . '</table>'
    . '<div class="bar">'
    . '<a class="btn muted" href="javascript:window.print()">打印</a>'
    . '<a class="btn primary" href="' . $e($downloadUrl) . '">下载 Word 报告</a>'
    . '</div>'
    . '<div class="meta">站点：' . $e($row['site_name']) . ' · 提交人：' . $e($row['create_by']) . ' · 提交时间：' . $e($row['create_time']) . '</div>'
    . '</div></body></html>';
exit;
