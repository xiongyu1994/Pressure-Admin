<?php
/** 安全阀校验台账 xlsx 下载 / 打印服务（公开访问，无鉴权；与 commission_docx.php 同模式）
 *
 *  入口（部署在 /inspection-api/ledger.php）：
 *    ledger.php?ids=1,2,3           → 下载填充后的「安全阀校验台账」xlsx（附件下载）
 *    ledger.php?ids=1,2,3&fmt=pdf   → 打印用 PDF（inline 输出）
 *
 *  数据：勾选的已完成工单（一行 = 一台工单阀门）；
 *  模板：模板管理（tpl 表）type='台账' 且启用的 xlsx（uploads/tpl/tpl_ledger.xlsx）；
 *  填充逻辑见 lib/xlsx_tpl.php 的 build_ledger_xlsx()；
 *  缓存：uploads/ledger/{年月}/{md5(ids)}.xlsx / .pdf（已完成工单数据不再变化，直接复用）。
 */

error_reporting(E_ERROR | E_PARSE);
require __DIR__ . '/config.php';
require __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/link_token.php';
require_once __DIR__ . '/lib/xlsx_tpl.php';
require_once __DIR__ . '/lib/convert.php';   // xlsx→PDF 队列转换（B 端「打印」用）

/* B 端前端跨域 fetch 下载，与 commission_docx.php 保持一致 */
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

/** HTML 错误页（下载/打印窗口给浏览器看，不用 JSON） */
function ledger_html_error($msg)
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh"><head><meta charset="utf-8"><title>安全阀校验台账</title>'
        . '<link rel="icon" type="image/svg+xml" href="favicon.svg">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<style>body{font-family:sans-serif;background:#f5f6f8;display:flex;justify-content:center;align-items:center;height:100vh;margin:0}'
        . '.box{background:#fff;padding:40px 48px;border-radius:10px;box-shadow:0 4px 20px rgba(0,0,0,.08);text-align:center;color:#555}'
        . 'h2{margin:0 0 12px;color:#d03050;font-size:18px}p{margin:0;font-size:14px}</style></head>'
        . '<body><div class="box"><h2>无法生成台账</h2><p>' . htmlspecialchars($msg) . '</p></div></body></html>';
    exit;
}

/* ---------------- 参数：ids（工单，逗号分隔） ---------------- */
$idsRaw = trim((string) ($_GET['ids'] ?? ''));
if ($idsRaw === '') ledger_html_error('缺少参数 ids（勾选的工单）');
$ids = [];
foreach (explode(',', $idsRaw) as $s) {
    $v = (int) trim($s);
    if ($v > 0) $ids[$v] = $v;
}
$ids = array_values($ids);
if (!$ids) ledger_html_error('参数 ids 无有效工单');

/* ---------------- 站点绑定：令牌验签后校验所有工单同属该站点 ----------------
 * 前端传选中行里任一工单的 st（wo 令牌），这里取其中的站点 id，
 * 再要求所有 ids 都属于该站点——猜 id / 混入别站点工单一律拒绝。 */
$st = trim((string) ($_GET['st'] ?? ''));
if ($st === '') ledger_html_error('访问令牌缺失，请从系统内重新打开');
$t = link_token_verify($st, 'wo');
if (!$t) ledger_html_error('访问令牌无效，请从系统内重新打开');
$siteId = $t['site_id'];
$marks = implode(',', array_fill(0, count($ids), '?'));
$check = q_scalar(
    "SELECT COUNT(*) FROM workorder WHERE is_del = 0 AND site_id = ? AND id IN ($marks)",
    array_merge([$siteId], $ids)
);
if ((int) $check !== count($ids)) ledger_html_error('所选工单与当前站点不匹配');

/* ---------------- 数据：工单 + 检验结果 + 委托单地址，按传入顺序输出 ---------------- */
$fieldMarks = implode(',', $ids);
$rows = q_all(
    "SELECT w.*, r.set_press AS r_set_press, r.tightness_press AS r_tightness_press,
            r.test_media AS r_test_media, r.parity AS r_parity, r.test_status AS r_test_status,
            r.testing_pressure3 AS r_testing_pressure3,
            c.address AS c_address
     FROM workorder w
     LEFT JOIN workorder_result r ON r.workorder_id = w.id
     LEFT JOIN commission c ON c.id = w.commission_id
     WHERE w.is_del = 0 AND w.site_id = ? AND w.id IN ($marks)
     ORDER BY FIELD(w.id, $fieldMarks)",
    array_merge([$siteId], $ids)
);
if (!$rows) ledger_html_error('未找到对应工单');

/* ---------------- 模板：模板管理 type='台账' 且启用的 xlsx ---------------- */
$tpl = q_one("SELECT * FROM tpl WHERE type = '台账' AND status = 1 AND is_del = 0 AND file_path <> '' ORDER BY id DESC LIMIT 1");
if (!$tpl) ledger_html_error('模板管理中未找到启用状态的「台账」模板');
$tplPath = __DIR__ . '/' . ltrim(str_replace('\\', '/', $tpl['file_path']), '/');
if (!is_file($tplPath)) ledger_html_error('台账模板文件不存在：' . htmlspecialchars($tpl['file_path']));

/* ---------------- 缓存路径：uploads/ledger/{年月}/{md5(ids)}.xlsx ---------------- */
$key = md5(implode(',', $ids));
$m = date('Ym');
$xlsxPath = __DIR__ . '/uploads/ledger/' . $m . '/ledger_' . count($rows) . '_' . $key . '.xlsx';
@mkdir(dirname($xlsxPath), 0777, true);

if (!is_file($xlsxPath)) {
    $tmp = build_ledger_xlsx($rows, $tplPath, $xlsxPath . '.tmp');
    if ($tmp === '' || !is_file($tmp)) {
        ledger_html_error('台账生成失败，请检查模板文件格式（占位符：${cust_name} / ${order_code} 等）');
    }
    if (!@rename($tmp, $xlsxPath)) {
        if (!@copy($tmp, $xlsxPath)) {
            @unlink($tmp);
            ledger_html_error('台账文件写入失败，请检查 uploads/ledger 目录权限');
        }
        @unlink($tmp);
    }
}

/* ---------------- 打印用 PDF：ledger.php?ids=..&fmt=pdf ---------------- */
if (isset($_GET['fmt']) && $_GET['fmt'] === 'pdf') {
    $pdfPath = preg_replace('/\.xlsx$/', '.pdf', $xlsxPath);
    if (!is_file($pdfPath)) {
        if (!convert_file_via_worker($xlsxPath, $pdfPath, '安全阀校验台账', 'xlsx', 'ledger_' . $key, false)) {
            ledger_html_error('台账 PDF 转换失败，请联系管理员检查服务器 WPS 表格/Excel 环境');
        }
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="ledger_' . $key . '.pdf"');
    header('Content-Length: ' . filesize($pdfPath));
    header('Cache-Control: no-store');
    readfile($pdfPath);
    exit;
}

$fname = '台账' . date('ymd') . '.xlsx'; // 与参考视频一致：台账261201.xlsx
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header("Content-Disposition: attachment; filename=\"ledger_" . date('ymd') . ".xlsx\"; filename*=UTF-8''" . rawurlencode($fname));
header('Content-Length: ' . filesize($xlsxPath));
header('Cache-Control: no-store');
readfile($xlsxPath);
exit;
