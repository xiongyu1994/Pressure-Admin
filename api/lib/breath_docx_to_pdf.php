<?php
/** 呼吸阀报告 docx → PDF 转换（CLI 子进程专用）
 *
 *  为什么单独一个 CLI 脚本：Apache(php-cgi) 会话下 WPS/Word 的 COM 激活会失败
 *  （0x80040154），而 CLI 会话中 KWPS/Word COM 可用。Web 入口通过 exec 调起
 *  本脚本，传入 docx 与 pdf 绝对路径，同步产出 PDF。
 *
 *  用法：php.exe breath_docx_to_pdf.php <src.docx> <dst.pdf> [PDF标题]
 *  输出：成功 "OK <bytes>"，失败 "ERR <reason>"；退出码 0 成功 / 非 0 失败。
 */
error_reporting(E_ERROR | E_PARSE);

$src = $argv[1] ?? '';
$dst = $argv[2] ?? '';
$title = $argv[3] ?? '';
if ($src === '' || $dst === '') { echo "ERR missing args\n"; exit(1); }

$com = null;
foreach (['KWPS.Application', 'Word.Application'] as $progId) {
    try {
        $com = new COM($progId);
        $com->Visible = false;
        $com->DisplayAlerts = 0;
        break;
    } catch (Exception $e) { /* 尝试下一个 */ }
}
if (!$com) { echo "ERR COM unavailable\n"; exit(1); }

$doc = null;
try {
    $srcAbs = realpath($src);
    if (!$srcAbs) { echo "ERR docx not found\n"; exit(1); }
    $doc = $com->Documents->Open($srcAbs, false, true);
    if (!$doc) { echo "ERR open failed\n"; exit(1); }
    if ($title !== '') {
        try {
            $titleLocal = function_exists('iconv') ? iconv('UTF-8', 'GB2312', $title) : $title;
            $doc->BuiltInDocumentProperties->Item('Title')->Value = $titleLocal;
        } catch (Exception $e) { /* 标题写入失败不影响转换 */ }
    }
    $dstWin = str_replace('/', '\\', $dst);
    try {
        $doc->ExportAsFixedFormat($dstWin, 17);   // wdExportFormatPDF
    } catch (Exception $e) {
        $doc->SaveAs2($dstWin, 17);               // 备用：wdFormatPDF
    }
    if (!is_file($dst)) { echo "ERR pdf not generated\n"; exit(1); }
    echo 'OK ' . filesize($dst) . "\n";
    exit(0);
} catch (Exception $e) {
    echo 'ERR ' . $e->getMessage() . "\n";
    exit(1);
} finally {
    if ($doc) { try { $doc->Close(false); } catch (Exception $e) {} }
    try { $com->Quit(); } catch (Exception $e) {}
}
