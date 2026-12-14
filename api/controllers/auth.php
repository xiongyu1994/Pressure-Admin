<?php
/** 登录 / 登出 / 用户信息 */

/** GET /login/nonce —— 登录密码加密用的挑战值（短时效签名） */
function api_login_nonce()
{
    ok(['nonce' => make_login_nonce()]);
}

function api_login()
{
    $account  = trim((string) param('account', ''));
    $password = (string) param('password', '');
    $nonce    = (string) param('nonce', '');

    if ($account === '' || $password === '') {
        err('请输入账号和密码');
    }

    $user = q_one('SELECT * FROM sys_user WHERE account = ? AND is_del = 0', [$account]);
    // 兼容：新前端传 md5(md5(密码)+nonce)，老前端仍传明文 md5
    if (!$user || !check_login_password($password, $user['password'], $nonce)) {
        err('账号或密码错误');
    }
    if ((int) $user['status'] !== 1) {
        err('账号已被停用，请联系管理员');
    }

    // 单点登录：每次登录生成新 token 覆盖旧的，旧 token 立即失效，
    // 同一账号在其它浏览器/设备上的旧会话下次请求会 401，前端自动跳登录页（被挤下线）。
    $token = generate_token();
    q_update('sys_user', [
        'login_token'  => $token,
        'token_expire' => time() + TOKEN_TTL,
        'last_time'    => date('Y-m-d H:i:s'),
        'last_ip'      => $_SERVER['REMOTE_ADDR'] ?? '',
    ], 'id = ?', [$user['id']]);

    ok([
        'token'       => $token,
        'expiresIn'   => TOKEN_TTL,
        'id'          => (int) $user['id'],
        'name'        => $user['name'],
        'account'     => $user['account'],
        'unitName'    => $user['unit_name'],
        'identity'    => $user['identity'],
        'siteId'      => (int) ($user['site_id'] ?? 0),
        'siteName'    => current_site_name($user),
        'permissions' => user_permissions($user),
    ]);
}

function api_logout()
{
    $user = current_user(false);
    if ($user) {
        q_update('sys_user', ['login_token' => '', 'token_expire' => 0], 'id = ?', [$user['id']]);
    }
    ok(null);
}

function api_user_info()
{
    $user = current_user();
    ok([
        'id'          => (int) $user['id'],
        'name'        => $user['name'],
        'account'     => $user['account'],
        'phone'       => $user['phone'],
        'unitName'    => $user['unit_name'],
        'identity'    => $user['identity'],
        'sign'        => $user['sign'],
        'lastTime'    => $user['last_time'],
        'lastIp'      => $user['last_ip'],
        'siteId'      => (int) ($user['site_id'] ?? 0),
        'siteName'    => current_site_name($user),
        'permissions' => user_permissions($user),
    ]);
}
