import { API_UNREACHABLE } from '@/utils/apiError'

/**
 * 前端请求封装（fetch 版，无需额外依赖）
 * 配合 admin-system/api 后端使用，响应格式 { code, message, data }
 *
 * 用法示例：
 *   import request from '@/utils/request'
 *   const data = await request.post('/login', { account: 'admin', password: 'admin123' })
 *   const list = await request.get('/workorder/list', { status: 'wait', page: 1, limit: 15 })
 */

let TOKEN = localStorage.getItem('api_token') || ''

/** 实时取 token：模块级变量可能因旧标签页/多窗口脱节，每次请求以 localStorage 为准 */
function resolveToken() {
  return TOKEN || localStorage.getItem('api_token') || ''
}

export function setToken(token) {
  TOKEN = token || ''
  if (token) localStorage.setItem('api_token', token)
  else localStorage.removeItem('api_token')
}

export function getToken() {
  return TOKEN
}

/**
 * 后端地址：由环境变量 VITE_API_BASE 决定，按运行模式自动切换（见 .env.development / .env.test / .env.production）
 *   - npm run dev / dev:test     本地开发，分别连本地 phpstudy 或云端测试服务器
 *   - npm run build:local / build:test / build  打包，分别连本地 / 测试 / 云端同域
 * 路由采用伪静态形式（.htaccess / nginx 已配置），如 {API_BASE}/system/menu/list
 */
const API_BASE = (import.meta.env.VITE_API_BASE || 'http://localhost/inspection-api').replace(/\/+$/, '')

/** 供图片等静态资源拼接完整地址（如委托单签名图片） */
export { API_BASE }

/** 伪静态不可用（Apache 未开 mod_rewrite / AllowOverride 未生效）时的兜底地址 */
const LEGACY_BASE = API_BASE + '/index.php?s='

function buildUrl(base, path, queryString) {
  const url = base + path.replace(/^\//, '')
  if (!queryString) return url
  return url + (url.includes('?') ? '&' : '?') + queryString
}

async function request(method, path, params = {}) {
  let queryString = ''
  let body

  if (method === 'GET') {
    queryString = Object.entries(params)
      .filter(([, v]) => v !== undefined && v !== null && v !== '')
      .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`)
      .join('&')
  } else {
    body = JSON.stringify(params)
  }

  const headers = { 'Content-Type': 'application/json' }
  const token = resolveToken()
  if (token) {
    // phpstudy 的 Apache（CGI 模式）会丢弃 Authorization 头，
    // 因此同时通过自定义 Token 头传 token（后端两种方式都支持）
    headers.Authorization = 'Bearer ' + token
    headers.Token = token
  }

  let res
  try {
    res = await fetch(buildUrl(API_BASE + '/', path, queryString), { method, headers, body })
    // 404 且返回的不是 JSON，说明伪静态未生效，退回 index.php?s= 形式重试一次
    if (res.status === 404) {
      const contentType = res.headers.get('content-type') || ''
      if (!contentType.includes('application/json')) {
        res = await fetch(buildUrl(LEGACY_BASE, path, queryString), { method, headers, body })
      }
    }
  } catch (e) {
    // 后端服务未启动 / 连接被拒：统一转成中文错误，避免各页面弹出 "Failed to fetch"
    const err = new Error(API_UNREACHABLE)
    err.code = 'NETWORK'
    err.msg = API_UNREACHABLE
    err.isConnectionError = true
    return Promise.reject(err)
  }

  const json = await res.json().catch(() => ({ code: -1, message: '响应解析失败' }))

  if (json.code === 401) {
    // 登录过期：清空本地登录态（含 Pinia 内存态，否则路由守卫会弹回工作台），跳转登录页
    TOKEN = ''
    localStorage.removeItem('api_token')
    localStorage.removeItem('admin_token')
    // 动态引入避免循环依赖（user store 也引用了本模块）
    import('@/store/user').then(({ useUserStore }) => useUserStore().forceLogout())
  }
  if (json.code !== 0) {
    // 带上后端返回码，便于页面区分「业务错误」与「后端服务未连接」两类提示
    const err = new Error(json.message || '请求失败')
    err.code = json.code
    err.msg = json.message || ''
    return Promise.reject(err)
  }
  return json.data
}

export default {
  get: (path, params) => request('GET', path, params),
  post: (path, params) => request('POST', path, params),
}
