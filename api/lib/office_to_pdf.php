<?php
/**
 * Linux 服务器 Office 文档转 PDF。
 *
 * Windows 继续使用原有 WPS/Word COM + 计划任务 worker；
 * TencentOS/CentOS/Ubuntu 等 Linux 使用 LibreOffice headless 同步转换。
 */

function office_to_pdf_is_windows()
{
    if (defined('PHP_OS_FAMILY')) {
        return PHP_OS_FAMILY === 'Windows';
    }
    return DIRECTORY_SEPARATOR === '\\';
}

function office_to_pdf_log($message, $logFn = null)
{
    $line = '[office_to_pdf] ' . $message;
    if (is_string($logFn) && function_exists($logFn)) {
        call_user_func($logFn, $message);
        return;
    }
    if (is_callable($logFn)) {
        call_user_func($logFn, $message);
        return;
    }
    @error_log($line);
}

function office_to_pdf_binary()
{
    $configured = getenv('INSPECTION_LIBREOFFICE_BIN');
    $candidates = [];
    if ($configured) $candidates[] = $configured;
    $candidates[] = '/usr/bin/libreoffice';
    $candidates[] = '/usr/bin/soffice';
    $candidates[] = '/usr/local/bin/soffice';
    foreach ($candidates as $bin) {
        if ($bin && is_executable($bin)) return $bin;
    }
    unset($out, $rc);
    @exec('command -v libreoffice 2>/dev/null', $out, $rc);
    if ($rc === 0 && !empty($out[0]) && is_executable(trim($out[0]))) return trim($out[0]);
    return '';
}

function office_to_pdf_remove_dir($dir)
{
    if (!is_dir($dir)) return;
    $items = @scandir($dir);
    if (!$items) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . '/' . $item;
        if (is_dir($path) && !is_link($path)) {
            office_to_pdf_remove_dir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * 将 docx/xlsx 转为指定 PDF 路径。
 * 成功返回 true，失败返回 false；$logFn 可传项目已有日志函数名。
 */
function office_to_pdf($srcPath, $pdfPath, $title = '', $logFn = null)
{
    if (!is_file($srcPath)) {
        office_to_pdf_log('源文件不存在: ' . $srcPath, $logFn);
        return false;
    }

    $bin = office_to_pdf_binary();
    if ($bin === '') {
        office_to_pdf_log('未找到 LibreOffice，请先安装 libreoffice / libreoffice-writer / libreoffice-calc', $logFn);
        return false;
    }

    $outDir = dirname($pdfPath);
    if (!is_dir($outDir)) @mkdir($outDir, 0777, true);
    if (!is_dir($outDir)) {
        office_to_pdf_log('PDF 输出目录无法创建: ' . $outDir, $logFn);
        return false;
    }

    $ext = strtolower(pathinfo($srcPath, PATHINFO_EXTENSION));
    $filter = ($ext === 'xlsx' || $ext === 'xls') ? 'calc_pdf_Export' : 'writer_pdf_Export';
    $profile = sys_get_temp_dir() . '/inspection-lo-' . md5($pdfPath . microtime(true));
    $profileUri = 'file://' . str_replace(' ', '%20', $profile);

    $cmd = escapeshellarg($bin)
        . ' --headless --norestore --nolockcheck'
        . ' -env:UserInstallation=' . escapeshellarg($profileUri)
        . ' --convert-to pdf:' . $filter
        . ' --outdir ' . escapeshellarg($outDir)
        . ' ' . escapeshellarg($srcPath) . ' 2>&1';

    unset($out, $rc);
    @exec($cmd, $out, $rc);

    $generated = $outDir . '/' . pathinfo($srcPath, PATHINFO_FILENAME) . '.pdf';
    if (!is_file($generated) && $rc !== 0) {
        office_to_pdf_log('LibreOffice 转换失败 rc=' . $rc . ' ' . implode(' ', $out), $logFn);
        office_to_pdf_remove_dir($profile);
        return false;
    }
    if (!is_file($generated)) {
        office_to_pdf_log('LibreOffice 未产出 PDF: ' . implode(' ', $out), $logFn);
        office_to_pdf_remove_dir($profile);
        return false;
    }

    if (realpath($generated) !== realpath($pdfPath)) {
        if (!@rename($generated, $pdfPath)) {
            if (!@copy($generated, $pdfPath)) {
                office_to_pdf_log('PDF 写入失败: ' . $pdfPath, $logFn);
                office_to_pdf_remove_dir($profile);
                return false;
            }
            @unlink($generated);
        }
    }

    office_to_pdf_remove_dir($profile);
    return is_file($pdfPath);
}
