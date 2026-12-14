<?php
/** 委托单 xlsx 下载 / 打印服务（公开访问，无鉴权；与 record.php 同模式）
 *
 *  入口（与 index.php 平级，部署在 /inspection-api/commission_docx.php）：
 *    commission_docx.php?id={委托单ID}           → 下载填充后的「委托单」xlsx（附件下载）
 *    commission_docx.php?id={委托单ID}&fmt=pdf   → 打印用 PDF（inline 输出）
 *
 *  模板：模板管理（tpl 表）type='委托单' 且启用的 xlsx（file_path 如 uploads/tpl/tpl_commission.xlsx）；
 *  填充逻辑见 lib/xlsx_tpl.php；
 *  缓存：uploads/commission/{委托年月}/{编号}_commission.xlsx / .pdf。
 */

error_reporting(E_ERROR | E_PARSE);
require __DIR__ . '/config.php';
require __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/link_token.php';
require_once __DIR__ . '/lib/sign_img.php';
require_once __DIR__ . '/lib/xlsx_tpl.php';
require_once __DIR__ . '/lib/convert.php';   // xlsx→PDF 队列转换（B 端「打印」用）

/* B 端前端跨域 fetch 下载，与 lib/resp.php / record.php 保持一致 */
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

/** HTML 错误页（下载页给浏览器看，不用 JSON） */
function commission_html_error($msg)
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh"><head><meta charset="utf-8"><title>委托单</title>'
        . '<link rel="icon" type="image/svg+xml" href="favicon.svg">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<style>body{font-family:sans-serif;background:#f5f6f8;display:flex;justify-content:center;align-items:center;height:100vh;margin:0}'
        . '.box{background:#fff;padding:40px 48px;border-radius:10px;box-shadow:0 4px 20px rgba(0,0,0,.08);text-align:center;color:#555}'
        . 'h2{margin:0 0 12px;color:#d03050;font-size:18px}p{margin:0;font-size:14px}</style></head>'
        . '<body><div class="box"><h2>无法处理委托单</h2><p>' . htmlspecialchars($msg) . '</p></div></body></html>';
    exit;
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if (!$id) commission_html_error('缺少委托单参数 id');

// 站点绑定：委托单 id 虽全局唯一，仍校验令牌里的站点归属，防止猜 id 读到别家委托单
$st = trim((string) ($_GET['st'] ?? ''));
if ($st === '') commission_html_error('访问令牌缺失，请从系统内重新打开');
$t = link_token_one_id($st, 'co');
if (!$t || $t['id'] !== $id) commission_html_error('访问令牌无效，请从系统内重新打开');

$c = q_one('SELECT * FROM commission WHERE id = ? AND site_id = ? AND is_del = 0', [$id, $t['site_id']]);
if (!$c) commission_html_error('未找到对应委托单');

$valves = q_all('SELECT * FROM commission_valve WHERE commission_id = ? ORDER BY id', [$id]);
if (!$valves) commission_html_error('委托单「' . htmlspecialchars($c['code']) . '」下没有安全阀');

/* 每台阀门对应的检验编号（一个阀门一台工单；未生成工单留空） */
$orderCodes = [];
$wos = q_all('SELECT valve_id, order_code FROM workorder WHERE commission_id = ? AND is_del = 0', [$id]);
foreach ($wos as $w) {
    if (!empty($w['order_code'])) $orderCodes[(int) $w['valve_id']] = $w['order_code'];
}

/* 模板：模板管理中 type='委托单' 且启用的 xlsx */
$tpl = q_one("SELECT * FROM tpl WHERE type = '委托单' AND status = 1 AND is_del = 0 AND file_path <> '' ORDER BY id DESC LIMIT 1");
if (!$tpl) commission_html_error('模板管理中未找到启用状态的「委托单」模板');
$tplPath = __DIR__ . '/' . ltrim(str_replace('\\', '/', $tpl['file_path']), '/');
if (!is_file($tplPath)) commission_html_error('委托单模板文件不存在：' . htmlspecialchars($tpl['file_path']));

/* 委托人签名（手机手写）PNG：sign_prepare_png 预处理后嵌入（60×30mm 占位符 2:1 比例一致） */
$signPng = '';
if (!empty($c['sign_img'])) {
    $sp = __DIR__ . '/' . ltrim(str_replace('\\', '/', $c['sign_img']), '/');
    if (is_file($sp)) $signPng = (string) file_get_contents(sign_prepare_png($sp));
}

/* 接收人签名：录入审核角色人员（sys_user.identity='录入审核'）的签名，取首个已上传者 */
$accSignPng = '';
$accUser = q_one("SELECT sign FROM sys_user WHERE identity = '录入审核' AND is_del = 0 AND sign <> '' ORDER BY id LIMIT 1");
if ($accUser && !empty($accUser['sign'])) {
    $asp = __DIR__ . '/' . ltrim(str_replace('\\', '/', $accUser['sign']), '/');
    if (is_file($asp)) $accSignPng = (string) file_get_contents(sign_prepare_png($asp));
}

/* 缓存路径：uploads/commission/{site}/{委托年月}/{编号}_commission.xlsx（按站点分层，避免编号撞车覆盖） */
$m = $c['create_time'] ? date('Ym', strtotime($c['create_time'])) : date('Ym');
$sub = (int) ($c['site_id'] ?? 0) > 0 ? 's' . (int) $c['site_id'] . '/' : '';
$xlsxPath = __DIR__ . '/uploads/commission/' . $sub . $m . '/' . $c['code'] . '_commission.xlsx';
@mkdir(dirname($xlsxPath), 0777, true);

/* 数据更新（签名/修改）晚于缓存则重建 */
$latest = max(strtotime($c['update_time'] ?: '0'), strtotime($c['sign_time'] ?: '0'), strtotime($c['create_time'] ?: '0'));
$needBuild = !is_file($xlsxPath) || filemtime($xlsxPath) < $latest;

if ($needBuild) {
    $tmp = build_commission_xlsx($c, $valves, $orderCodes, $tplPath, $xlsxPath . '.tmp', $signPng, $accSignPng);
    if ($tmp === '' || !is_file($tmp)) {
        commission_html_error('委托单生成失败，请检查模板文件格式（占位符：${code} / __vavle_model__ 等）');
    }
    if (!@rename($tmp, $xlsxPath)) {
        if (!@copy($tmp, $xlsxPath)) {
            @unlink($tmp);
            commission_html_error('委托单文件写入失败，请检查 uploads/commission 目录权限');
        }
        @unlink($tmp);
    }
}

/* 模板 fitToPage 打印缩放系数（实测：sheet 尺寸 × 0.788 = 纸上尺寸）；PDF 专版按 1/该值反向补偿 */
const COMMISSION_PDF_FIT = 0.788;

/* ---------------- 打印用 PDF：commission_docx.php?id=xx&fmt=pdf ---------------- */
if (isset($_GET['fmt']) && $_GET['fmt'] === 'pdf') {
    $pdfPath = preg_replace('/\.xlsx$/', '.pdf', $xlsxPath);
    // 数据更新过才重转；PDF 专版按 fitToPage 缩放反向补偿重排（下载 xlsx 与打印 PDF 签名尺寸一致）
    if (!is_file($pdfPath) || filemtime($pdfPath) < $latest) {
        $tmpCopy = dirname($xlsxPath) . '/_tmp_' . $c['code'] . '_commission.xlsx';
        $tmp = build_commission_xlsx($c, $valves, $orderCodes, $tplPath, $tmpCopy, $signPng, $accSignPng, 1 / COMMISSION_PDF_FIT);
        if ($tmp === '' || !is_file($tmp)) {
            @unlink($tmpCopy);
            commission_html_error('委托单生成失败，请检查模板文件格式（占位符：${code} / __vavle_model__ 等）');
        }
        if (!convert_file_via_worker($tmpCopy, $pdfPath, '安全阀校验委托单', 'xlsx', $c['code'], false)) {
            @unlink($tmpCopy);
            commission_html_error('委托单 PDF 转换失败，请联系管理员检查服务器 WPS 表格/Excel 环境');
        }
        @unlink($tmpCopy);
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="commission_' . $c['code'] . '.pdf"');
    header('Content-Length: ' . filesize($pdfPath));
    header('Cache-Control: no-store');
    readfile($pdfPath);
    exit;
}

$fname = '安全阀校验委托单_' . $c['code'] . '.xlsx';
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header("Content-Disposition: attachment; filename=\"commission_" . $c['code'] . ".xlsx\"; filename*=UTF-8''" . rawurlencode($fname));
header('Content-Length: ' . filesize($xlsxPath));
header('Cache-Control: no-store');
readfile($xlsxPath);
exit;
