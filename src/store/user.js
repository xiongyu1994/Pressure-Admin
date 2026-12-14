import { defineStore } from 'pinia'
import router from '@/router'
import request, { setToken, getToken } from '@/utils/request'
import { md5 } from '@/utils/md5'

function persist(key, value) {
  if (value === null || value === undefined) {
    localStorage.removeItem(key)
  } else {
    localStorage.setItem(key, typeof value === 'string' ? value : JSON.stringify(value))
  }
}

export const useUserStore = defineStore('user', {
  state: () => ({
    token: getToken() || '',
    name: localStorage.getItem('admin_name') || '',
    roles: JSON.parse(localStorage.getItem('admin_roles') || '[]'),
    permissions: JSON.parse(localStorage.getItem('admin_perms') || '[]'),
    siteId: Number(localStorage.getItem('admin_site_id') || 0),
    siteName: localStorage.getItem('admin_site_name') || ''
  }),
  getters: {
    isLoggedIn: (s) => !!s.token
  },
  actions: {
    /** 登录（POST /login，密码经 nonce 挑战值加密传输） */
    async login(username, password) {
      // 先取服务端签名的挑战值，再传 md5(md5(明文)+nonce)；取不到则退回明文兼容老后端
      let nonce = ''
      try {
        const challenge = await request.get('/login/nonce')
        nonce = challenge && challenge.nonce ? challenge.nonce : ''
      } catch { nonce = '' }
      const plain = String(password || '')
      const passwordForWire = nonce ? md5(md5(plain) + nonce) : plain

      const data = await request.post('/login', {
        account: String(username || '').trim(),
        password: passwordForWire,
        nonce
      })
      this.token = data.token
      this.name = data.name
      this.roles = [data.identity || 'user']
      this.permissions = data.permissions || []
      this.siteId = Number(data.siteId || 0)
      this.siteName = data.siteName || ''
      setToken(data.token)
      persist('admin_token', this.token)
      persist('admin_name', this.name)
      persist('admin_roles', this.roles)
      persist('admin_perms', this.permissions)
      persist('admin_site_id', this.siteId)
      persist('admin_site_name', this.siteName)
      return data
    },
    /** 拉取当前用户信息（个人信息弹窗用） */
    fetchUserInfo() {
      return request.get('/user/info')
    },
    /** 刷新页面时同步服务端最新权限（避免本地缓存过期导致菜单/按钮缺失） */
    async syncPermissions() {
      const data = await this.fetchUserInfo()
      if (data && data.permissions) {
        this.permissions = data.permissions
        persist('admin_perms', this.permissions)
      }
      if (data) {
        this.siteId = Number(data.siteId || 0)
        this.siteName = data.siteName || ''
        persist('admin_site_id', this.siteId)
        persist('admin_site_name', this.siteName)
        // 身份变更（如被改为超级管理员）后刷新页面能立即生效，superOnly 菜单随之更新
        if (data.identity) {
          this.roles = [data.identity]
          persist('admin_roles', this.roles)
        }
      }
      return data
    },
    /**
     * 本地强制登出（401 登录过期时由 request.js 调用）：
     * 只清空本地登录态并跳转登录页，不请求后端（避免再次 401 死循环）。
     */
    forceLogout() {
      this.token = ''
      this.name = ''
      this.roles = []
      this.permissions = []
      this.siteId = 0
      this.siteName = ''
      setToken('')
      persist('admin_token', null)
      persist('admin_name', null)
      persist('admin_roles', null)
      persist('admin_perms', null)
      persist('admin_site_id', null)
      persist('admin_site_name', null)

      import('@/store/permission').then(({ usePermissionStore }) => {
        usePermissionStore().reset()
      })
      import('@/store/app').then(({ useAppStore }) => {
        useAppStore().resetTags()
      })
      import('@/store/business').then(({ useBusinessStore }) => {
        useBusinessStore().reset()
      })
      import('@/store/menu').then(({ useMenuStore }) => {
        useMenuStore().reset()
      })
      if (router.currentRoute.value.path !== '/login') router.push('/login')
    },
    async logout() {
      // 后端销毁 token（失败不阻塞登出流程）
      request.post('/logout').catch(() => {})
      this.forceLogout()
    }
  }
})
