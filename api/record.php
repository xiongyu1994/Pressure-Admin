<?php
/** 校验记录 docx 下载服务（公开访问，无鉴权）
 *
 *  入口（与 index.php 平级，部署在 /inspection-api/record.php）：
 *    record.php?code={检验编号}  → 下载填充后的「安全阀校验记录」docx（附件下载）
 *
 *  C 端提交校验结果时（capi.php api_c_task_result）已同步生成缓存；此处缓存命中直接
 *  输出，缺失/过期则现场生成。模板：uploads/tpl/tpl_check_record.docx，
 *  生成逻辑见 lib/record_docx.php，缓存：uploads/report/{校验年月}/{编号}_record.docx。
 */

error_reporting(E_ERROR | E_PARSE);
require __DIR__ . '/config.php';
require __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/link_token.php';
require_once __DIR__ . '/lib/docx_tpl.php';
require_once __DIR__ . '/lib/record_docx.php';
require_once __DIR__ . '/lib/convert.php';   // docx→PDF 队列转换（B 端「打印」用）

/* B 端前端跨域 fetch 下载 docx，与 lib/resp.php / report.php 保持一致 */
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization, Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

/** HTML 错误页（下载页给浏览器看，不用 JSON） */
function record_html_error($msg)
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh"><head><meta charset="utf-8"><title>校验记录</title>'
        . '<link rel="icon" type="image/svg+xml" href="favicon.svg">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<style>body{font-family:sans-serif;background:#f5f6f8;display:flex;justify-content:center;align-items:center;height:100vh;margin:0}'
        . '.box{background:#fff;padding:40px 48px;border-radius:10px;box-shadow:0 4px 20px rgba(0,0,0,.08);text-align:center;color:#555}'
        . 'h2{margin:0 0 12px;color:#d03050;font-size:18px}p{margin:0;font-size:14px}</style></head>'
        . '<body><div class="box"><h2>无法下载校验记录</h2><p>' . htmlspecialchars($msg) . '</p></div></body></html>';
    exit;
}

$code = isset($_GET['code']) ? trim($_GET['code']) : '';
if ($code === '') record_html_error('缺少校验编号参数 code');

// 站点独立编号后 code 会跨站点重复：带令牌则按「id + 站点」精确定位；
// 无令牌仅当全库唯一命中才放行（兼容历史链接），多条一律拒绝。
$st = trim((string) ($_GET['st'] ?? ''));
if ($st !== '') {
    $t = link_token_one_id($st, 'wo');
    if (!$t) record_html_error('访问令牌无效，请从系统内重新打开');
    $wo = q_one('SELECT * FROM workorder WHERE id = ? AND site_id = ? AND order_code = ? AND is_del = 0 LIMIT 1',
        [$t['id'], $t['site_id'], $code]);
    if (!$wo) record_html_error('校验单不存在或已被删除');
} else {
    $rows = q_all('SELECT * FROM workorder WHERE order_code = ? AND is_del = 0', [$code]);
    if (count($rows) > 1) record_html_error('该校验编号存在多条记录，请从系统内打开带令牌的链接');
    $wo = count($rows) === 1 ? $rows[0] : null;
}
if (!$wo) record_html_error('未找到校验编号「' . htmlspecialchars($code) . '」对应的校验单');
$res = q_one('SELECT * FROM workorder_result WHERE workorder_id = ?', [$wo['id']]);
if (!$res) record_html_error('校验编号「' . htmlspecialchars($code) . '」尚未提交校验结果');

$insTime = $wo['inspector_time'] ?: ($res['create_time'] ?? '');
$siteId = (int) ($wo['site_id'] ?? 0);
$path = record_docx_path($code, $insTime, $siteId);
@mkdir(dirname($path), 0777, true);

// 缓存命中（文件存在且不比数据旧）直接输出，否则按模板现场生成
$latest = max(strtotime($wo['update_time'] ?: '0'), strtotime($res['create_time'] ?: '0'),
    @filemtime(__DIR__ . '/lib/record_docx.php') ?: 0,
    @filemtime(__DIR__ . '/uploads/tpl/tpl_check_record.docx') ?: 0);
$needBuild = !is_file($path) || filemtime($path) < $latest;

/** 校验记录 PDF 缓存路径：uploads/report/{site}/{YYYYMM}/{编号}_record.pdf */
if (!function_exists('record_pdf_path')) {
    function record_pdf_path($code, $insTime, $siteId = 0)
    {
        $m = $insTime ? date('Ym', strtotime($insTime)) : date('Ym');
        $sub = $siteId > 0 ? 's' . (int) $siteId . '/' : '';
        return __DIR__ . '/uploads/report/' . $sub . $m . '/' . $code . '_record.pdf';
    }
}

/* ---------------- 打印用 PDF：record.php?code=xxx&fmt=pdf ---------------- */
if (isset($_GET['fmt']) && $_GET['fmt'] === 'pdf') {
    if ($needBuild) {
        $tmp = build_record_docx($wo, $res);
        if ($tmp === '' || !is_file($tmp)) {
            record_html_error('校验记录生成失败，请检查模板文件 uploads/tpl/tpl_check_record.docx 是否存在');
        }
        if (!@rename($tmp, $path)) {
            if (!@copy($tmp, $path)) {
                @unlink($tmp);
                record_html_error('校验记录文件写入失败，请检查 uploads/report 目录权限');
            }
            @unlink($tmp);
        }
    }

    $pdfPath = record_pdf_path($code, $insTime, $siteId);
    // docx 缓存比 PDF 新（数据更新过）才重新转换；转换用临时副本，避免 worker 删掉缓存
    if (!is_file($pdfPath) || filemtime($pdfPath) < filemtime($path)) {
        $tmpCopy = dirname($path) . '/_tmp_' . $code . '_record.docx';
        @copy($path, $tmpCopy);
        if (!convert_docx_via_worker($tmpCopy, $pdfPath, '武汉翼华校验记录', $code, false)) {
            @unlink($tmpCopy);
            record_html_error('校验记录 PDF 转换失败，请联系管理员检查服务器 WPS/Word 环境');
        }
        @unlink($tmpCopy);
    }

    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="check_record_' . $code . '.pdf"');
    header('Content-Length: ' . filesize($pdfPath));
    header('Cache-Control: no-store');
    readfile($pdfPath);
    exit;
}

if ($needBuild) {
    $tmp = build_record_docx($wo, $res);
    if ($tmp === '' || !is_file($tmp)) {
        record_html_error('校验记录生成失败，请检查模板文件 uploads/tpl/tpl_check_record.docx 是否存在');
    }
    if (!@rename($tmp, $path)) {
        if (!@copy($tmp, $path)) {
            @unlink($tmp);
            record_html_error('校验记录文件写入失败，请检查 uploads/report 目录权限');
        }
        @unlink($tmp);
    }
}

$fname = '安全阀校验记录_' . $code . '.docx';
header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
header("Content-Disposition: attachment; filename=\"record_" . $code . ".docx\"; filename*=UTF-8''" . rawurlencode($fname));
header('Content-Length: ' . filesize($path));
header('Cache-Control: no-store');
readfile($path);
exit;
