import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'
import { fileURLToPath, URL } from 'node:url'

export default defineConfig(({ mode }) => {
  const env = loadEnv(mode, process.cwd(), 'VITE_')
  const apiBase = env.VITE_API_BASE || 'http://localhost/inspection-api'
  console.log(`\n[inspection-admin] 模式=${mode}  接口地址=${apiBase}\n`)

  return {
  plugins: [vue()],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url))
    }
  },
  css: {
    preprocessorOptions: {
      scss: {
        additionalData: '@use "@/styles/vars.scss" as *;'
      }
    }
  },
  server: {
    port: 5174,
    strictPort: true,
    host: true,
    open: true,
  }
  }
})
