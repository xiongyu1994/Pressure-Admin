<?php
/**
 * 移动端报告预览：HTML 页面 + PDF.js 逐页渲染为图片。
 *
 * 为什么不用 iframe / 微信原生 PDF：
 *  - 微信、支付宝直接打开 PDF 时顶部标题由客户端控制，只能显示域名/IP；
 *  - HTML 页面自带 <title>，顶部可显示「武汉翼华」；
 *  - PDF 只作为数据源，页面内用 canvas 渲染成图片并按屏宽缩放，无横向滚动条。
 *
 * 纯标准 HTML/JS，无任何微信/支付宝专有接口，两种扫码环境均可打开。
 */

function html_pdf_view($title, $pdfUrl, $downloadUrl, $faviconLinks, $subtitle = '')
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');

    $t = htmlspecialchars((string) $title, ENT_QUOTES, 'UTF-8');
    $pdfJs = json_encode((string) $pdfUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    echo '<!doctype html><html lang="zh"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . $t . '</title>'
        . $faviconLinks
        . '<style>'
        . '*{box-sizing:border-box}'
        . 'html,body{margin:0;padding:0;background:#eef1f5;overflow-x:hidden;'
        . 'font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;color:#303133}'
        . '#pages{width:100%;padding:12px 10px 60px}'
        . '#pages img.page{display:block;width:100%;height:auto;margin:0 0 12px;background:#fff;'
        . 'box-shadow:0 2px 12px rgba(0,0,0,.08)}'
        . '#loading{position:fixed;left:50%;top:50%;transform:translate(-50%,-50%);z-index:20;'
        . 'background:rgba(0,0,0,.7);color:#fff;border-radius:10px;padding:18px 22px;font-size:14px;text-align:center}'
        . '.spinner{width:26px;height:26px;margin:0 auto 10px;border:3px solid rgba(255,255,255,.35);'
        . 'border-top-color:#fff;border-radius:50%;animation:spin .8s linear infinite}'
        . '@keyframes spin{to{transform:rotate(360deg)}}'
        . '#tip{max-width:86%;margin:16px auto;padding:14px;background:#fff;border-radius:8px;'
        . 'color:#909399;font-size:13px;text-align:center;line-height:1.6}'
        . '#viewer{position:fixed;inset:0;z-index:50;background:rgba(0,0,0,.93);display:none;'
        . 'align-items:center;justify-content:center;overflow:auto}'
        . '#viewer img{max-width:100%;max-height:100%;display:block;transition:transform .18s ease}'
        . '#vclose{position:fixed;top:12px;right:16px;color:#fff;font-size:28px;line-height:1;z-index:51;cursor:pointer}'
        . '</style></head><body>'
        . '<div id="pages"></div>'
        . '<div id="loading"><div class="spinner"></div>报告加载中…</div>'
        . '<div id="tip" style="display:none"></div>'
        . '<div id="viewer"><span id="vclose">×</span><img id="vimg" alt="报告页面"></div>'
        . '<script src="pdfjs/pdf.min.js"></script>'
        . '<script>'
        . '(function(){'
        . 'var pdfUrl=' . $pdfJs . ';'
        . 'var box=document.getElementById("pages"),tip=document.getElementById("tip"),'
        . 'loading=document.getElementById("loading");'
        . 'function fail(e){loading.style.display="none";tip.style.display="block";'
        . 'tip.innerHTML="报告加载失败："+((e&&e.message)?e.message:"请稍后重试")'
        . '+"　<a href=\""+pdfUrl+"\">点此直接打开 PDF</a>";}'
        . 'if(!window.pdfjsLib){fail(new Error("预览组件未加载"));return;}'
        . 'var base=location.pathname.replace(/[^/]*$/, "");'
        . 'pdfjsLib.GlobalWorkerOptions.workerSrc=base+"pdfjs/pdf.worker.min.js";'
        . 'pdfjsLib.getDocument(pdfUrl).promise.then(function(pdf){'
        . 'var total=pdf.numPages,scale=2,chain=Promise.resolve();'
        . 'function one(n){return pdf.getPage(n).then(function(page){'
        . 'var vp=page.getViewport({scale:scale});'
        . 'var canvas=document.createElement("canvas");'
        . 'canvas.width=Math.floor(vp.width);canvas.height=Math.floor(vp.height);'
        . 'var ctx=canvas.getContext("2d");'
        . 'return page.render({canvasContext:ctx,viewport:vp}).promise.then(function(){'
        . 'var img=document.createElement("img");img.className="page";img.alt="第"+n+"页";'
        . 'img.src=canvas.toDataURL("image/png");box.appendChild(img);'
        . 'canvas.width=0;canvas.height=0;'
        . '});});}'
        . 'for(var i=1;i<=total;i++){chain=chain.then((function(n){return function(){return one(n);};})(i));}'
        . 'return chain.then(function(){loading.style.display="none";'
        . 'tip.style.display="block";tip.textContent="共 "+total+" 页 · 点击图片可放大";});'
        . '}).catch(fail);'
        . 'var viewer=document.getElementById("viewer"),vimg=document.getElementById("vimg"),zoomed=false;'
        . 'box.addEventListener("click",function(e){'
        . 'if(e.target&&e.target.className&&e.target.className.indexOf("page")>=0){'
        . 'vimg.src=e.target.src;zoomed=false;vimg.style.transform="none";viewer.style.display="flex";'
        . '}});'
        . 'viewer.addEventListener("click",function(e){'
        . 'if(e.target.id==="vclose"||e.target===viewer){viewer.style.display="none";return;}'
        . 'zoomed=!zoomed;vimg.style.transform=zoomed?"scale(2)":"none";'
        . '});'
        . '})();'
        . '</script></body></html>';
    exit;
}
