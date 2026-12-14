import { defineStore } from 'pinia'
import router, { asyncRoutes } from '@/router'

function checkNode(node, permissions, isSuperAdmin) {
  // superOnly 页面：仅「超级管理员」身份可见（与权限无关，站点管理员即使持有 * 也看不到）
  if (node.meta && node.meta.superOnly && !isSuperAdmin) return false
  if (!node.meta || !node.meta.permission) return true
  const perm = node.meta.permission
  if (permissions.includes('*')) return true
  // 支持 xxx:* 前缀通配（与后端 check_permission 规则一致）
  return permissions.some((p) => {
    if (p === perm) return true
    if (p.endsWith(':*')) {
      const prefix = p.slice(0, -1)
      return perm === p.slice(0, -2) || perm.startsWith(prefix)
    }
    return false
  })
}

/** 递归过滤路由树：目录节点只有存在可见子节点时才保留 */
export function filterRoutes(routes, permissions, isSuperAdmin = false) {
  const res = []
  for (const route of routes) {
    if (route.children && route.children.length) {
      const children = filterRoutes(route.children, permissions, isSuperAdmin)
      if (children.length) {
        res.push({ ...route, children })
      }
    } else if (checkNode(route, permissions, isSuperAdmin)) {
      res.push({ ...route })
    }
  }
  return res
}

/** 展开路由树，取出所有叶子页面路由，扁平注册到 Layout 下 */
function flattenLeafRoutes(routes, res = []) {
  for (const r of routes) {
    if (r.children && r.children.length) {
      flattenLeafRoutes(r.children, res)
    } else if (r.component) {
      res.push(r)
    }
  }
  return res
}

export const usePermissionStore = defineStore('permission', {
  state: () => ({
    /** 过滤后的菜单路由树（用于侧边栏渲染） */
    menuRoutes: [],
    isGenerated: false
  }),
  actions: {
    generateRoutes(permissions, isSuperAdmin = false) {
      const tree = filterRoutes(asyncRoutes, permissions, isSuperAdmin)
      this.menuRoutes = tree
      flattenLeafRoutes(tree).forEach((r) => {
        router.addRoute('Layout', { ...r })
      })
      this.isGenerated = true
    },
    reset() {
      this.menuRoutes = []
      this.isGenerated = false
    }
  }
})
