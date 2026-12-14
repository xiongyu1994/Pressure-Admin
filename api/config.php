<?php
/**
 * 数据库配置 —— 按你的 phpstudy 实际情况修改
 * 默认：MySQL root / root，端口 3306
 * 账号密码可在 phpstudy「数据库」页面查看/修改
 */
/** 环境变量优先，未配置时保留本地 phpstudy 默认值 */
if (!function_exists('inspection_env')) {
    function inspection_env($name, $default)
    {
        $value = getenv($name);
        return ($value === false || $value === '') ? $default : $value;
    }
}

define('DB_HOST', inspection_env('INSPECTION_DB_HOST', '127.0.0.1'));
define('DB_PORT', (int) inspection_env('INSPECTION_DB_PORT', '3306'));
define('DB_NAME', inspection_env('INSPECTION_DB_NAME', 'inspection'));
define('DB_USER', inspection_env('INSPECTION_DB_USER', 'root'));
define('DB_PASS', inspection_env('INSPECTION_DB_PASS', '123456'));
define('DB_CHARSET', 'utf8mb4');

/** 登录 token 有效期（秒）：7 天 */
define('TOKEN_TTL', 7 * 86400);

/** 呼吸阀报告设备免登录上传：上传密钥与默认站点
 *  HMI/采集机用 X-Upload-Key 调用 /breath/upload，无需登录 token。
 *  生产环境请通过环境变量 INSPECTION_BREATH_UPLOAD_KEY 改成随机字符串。 */
define('BREATH_UPLOAD_KEY', inspection_env('INSPECTION_BREATH_UPLOAD_KEY', 'bvm-upload-2026'));
define('BREATH_UPLOAD_SITE_ID', (int) inspection_env('INSPECTION_BREATH_UPLOAD_SITE_ID', '1'));

/** 调试模式：true 时接口异常会返回详细错误，联调结束后改为 false */
define('DEBUG', in_array(strtolower(inspection_env('INSPECTION_DEBUG', '1')), ['1', 'true', 'yes', 'on'], true));

/** 手机签名页访问地址（二维码里的地址，手机必须能访问到服务器；如 http://81.68.126.91/inspection-api）
 *  留空则自动按当前访问的域名/IP 拼接；用 localhost 打开后台时手机扫不了 */
define('SIGN_BASE_URL', inspection_env('INSPECTION_SIGN_BASE_URL', ''));
