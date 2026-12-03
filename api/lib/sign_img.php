<?php
/** 签名 PNG 嵌入前预处理（被 report.php / lib/record_docx.php 共用）
 *
 *  问题：手机签名画布接近整屏宽（约 1100×520），笔迹只占中间一小块，
 *  整图塞进模板 24×12mm 签名框后字迹被压得很小。
 *
 *  处理：按「非透明且非白色」像素找笔迹包围盒 → 留边裁剪 →
 *        居中 letterbox 到 2:1（与签名框比例一致，Word 按框拉伸不变形）。
 *  兼容：透明背景（手写板导出）与白底图（上传扫描件）均可识别。
 *
 *  返回处理后的临时文件路径；任何一步失败都原样返回源路径（不影响生成）。
 */
function sign_prepare_png($src)
{
    if (!$src || !is_file($src)) return $src;
    if (!function_exists('imagecreatefrompng')) return $src;

    $im = @imagecreatefrompng($src);
    if (!$im) return $src;
    imagesavealpha($im, true);

    $w = imagesx($im);
    $h = imagesy($im);
    if ($w < 10 || $h < 10) { imagedestroy($im); return $src; }

    /* 1. 笔迹包围盒：alpha 透明跳过；接近白色的背景像素跳过 */
    $minX = $w; $minY = $h; $maxX = -1; $maxY = -1;
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($im, $x, $y);
            $a = ($c >> 24) & 0x7F;                 // 127=全透明
            if ($a >= 110) continue;                // 半透明以下视为空白
            $r = ($c >> 16) & 0xFF;
            $g = ($c >> 8) & 0xFF;
            $b = $c & 0xFF;
            if ($r > 235 && $g > 235 && $b > 235) continue; // 白底
            if ($x < $minX) $minX = $x;
            if ($x > $maxX) $maxX = $x;
            if ($y < $minY) $minY = $y;
            if ($y > $maxY) $maxY = $y;
        }
    }
    if ($maxX < 0) { imagedestroy($im); return $src; }  // 全空白

    /* 2. 留边裁剪（边距约 2%） */
    $pad = (int) round(max($w, $h) * 0.02);
    $minX = max(0, $minX - $pad);
    $minY = max(0, $minY - $pad);
    $maxX = min($w - 1, $maxX + $pad);
    $maxY = min($h - 1, $maxY + $pad);
    $iw = $maxX - $minX + 1;
    $ih = $maxY - $minY + 1;
    if ($iw < 5 || $ih < 5) { imagedestroy($im); return $src; }

    /* 3. letterbox 到 2:1（_ph_sign 24×12mm 签名框比例），笔迹居中铺满 */
    if ($iw / $ih > 2) {
        $tw = $iw;
        $th = (int) round($iw / 2);
    } else {
        $th = $ih;
        $tw = (int) round($ih * 2);
    }
    $out = imagecreatetruecolor($tw, $th);
    imagesavealpha($out, true);
    imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
    imagecopy($out, $im, (int) (($tw - $iw) / 2), (int) (($th - $ih) / 2), $minX, $minY, $iw, $ih);

    $tmp = dirname($src) . '/_fit_' . basename($src);
    if (!@imagepng($out, $tmp)) {
        imagedestroy($out); imagedestroy($im);
        return $src;
    }
    imagedestroy($out);
    imagedestroy($im);
    return $tmp;
}

/** 放大模板中指定 descr 占位图的显示尺寸（mm；wp:extent 与 a:ext 同步改，仅命中同一 drawing 块） */
function drawing_resize_extent($xml, $descr, $mmW, $mmH)
{
    $cx = (int) round($mmW * 36000);
    $cy = (int) round($mmH * 36000);
    return preg_replace_callback('/<w:drawing>.*?<\/w:drawing>/s', function ($m) use ($descr, $cx, $cy) {
        $blk = $m[0];
        if (strpos($blk, 'descr="' . $descr . '"') === false) return $blk;
        $blk = preg_replace('/<wp:extent cx="\d+" cy="\d+"\s*\/>/',
            '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/>', $blk, 1);
        $blk = preg_replace('/<a:ext cx="\d+" cy="\d+"\s*\/>/',
            '<a:ext cx="' . $cx . '" cy="' . $cy . '"/>', $blk, 1);
        return $blk;
    }, $xml);
}
