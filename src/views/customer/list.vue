<script setup>
import { notifyError } from '@/utils/apiError'
import { ref, reactive, h, onMounted } from 'vue'
import { useMessage } from 'naive-ui'
import { NButton, NSpace } from 'naive-ui'
import { Search as SearchIcon, Refresh as RefreshIcon } from '@vicons/ionicons5'
import request from '@/utils/request'
import { hasPerm } from '@/utils/permission'
import { useUserStore } from '@/store/user'

const message = useMessage()
const userStore = useUserStore()
// 超级管理员（权限含 *）可跨站点查看客户；普通账号锁定在本站点
const isSuperAdmin = () => (userStore.permissions || []).includes('*')

const siteOptions = ref([])
async function loadSiteOptions() {
  try {
    // 站点管理接口本身已按站点隔离：普通账号只会拿到本站点，超管拿到全部
    const data = await request.get('/system/site/list', { page: 1, limit: 200 })
    siteOptions.value = (data.list || []).map((s) => ({ label: s.name, value: s.id }))
  } catch {}
}

onMounted(() => {
  loadSiteOptions()
  load()
})

/* ---------------- 搜索 ---------------- */
const loading = ref(false)
const list = ref([])
const total = ref(0)

const filter = reactive({ siteId: null, userName: '', clientTel: '', entrustTel: '' })

/** 分页配置：limit 始终与界面选择保持一致（服务端分页） */
const pagination = reactive({
  page: 1,
  pageSize: 20,
  itemCount: 0,
  showSizePicker: true,
  showQuickJumper: true,
  pageSizes: [20, 50, 100, 200, 300, 500],
  prefix: ({ itemCount }) => `共 ${itemCount} 条`,
  onChange: (page) => {
    pagination.page = page
    load()
  },
  onUpdatePageSize: (size) => {
    pagination.pageSize = size
    pagination.page = 1
    load()
  }
})

async function load() {
  loading.value = true
  try {
    const params = { page: pagination.page, limit: pagination.pageSize }
    if (filter.siteId) params.siteId = filter.siteId
    if (filter.userName) params.userName = filter.userName
    if (filter.clientTel) params.clientTel = filter.clientTel
    if (filter.entrustTel) params.entrustTel = filter.entrustTel
    const data = await request.get('/unit/list', params)
    list.value = data.list || data || []
    total.value = data.total || 0
    pagination.itemCount = total.value
  } catch (e) {
    notifyError(message, e, '加载客户列表失败')
  } finally {
    loading.value = false
  }
}

function search() {
  pagination.page = 1
  load()
}

function reset() {
  filter.siteId = null
  filter.userName = ''
  filter.clientTel = ''
  filter.entrustTel = ''
  pagination.page = 1
  load()
}

/* ---------------- 表格 ---------------- */
const fmt = (v) => (v === null || v === undefined || v === '' ? '/' : v)

const columns = [
  {
    title: '操作',
    key: 'ops',
    width: 110,
    fixed: 'left',
    render(row) {
      if (!hasPerm('customer:resetPwd')) return null
      return h(NSpace, { size: 4 }, {
        default: () => [
          h(NButton, { size: 'tiny', type: 'primary', secondary: true, onClick: () => resetPwd(row) }, { default: () => '重置密码' })
        ]
      })
    }
  },
  { title: '站点', key: 'siteName', width: 180, resizable: true, ellipsis: { tooltip: true }, render: (r) => fmt(r.siteName) },
  { title: '姓名', key: 'userName', width: 110, ellipsis: { tooltip: true }, render: (r) => fmt(r.userName) },
  { title: '手机号', key: 'mobile', width: 130, ellipsis: { tooltip: true }, render: (r) => fmt(r.mobile) },
  { title: '单位名称', key: 'name', minWidth: 200, ellipsis: { tooltip: true } },
  { title: '身份', key: 'identity', width: 100, ellipsis: { tooltip: true } },
  { title: '联系人', key: 'client', width: 110, ellipsis: { tooltip: true }, render: (r) => fmt(r.client) },
  { title: '联系人电话', key: 'clientTel', width: 130, ellipsis: { tooltip: true }, render: (r) => fmt(r.clientTel) },
  { title: '开户行', key: 'bankName', width: 140, ellipsis: { tooltip: true }, render: (r) => fmt(r.bankName) },
  { title: '申请单位', key: 'applyUnit', width: 140, ellipsis: { tooltip: true }, render: (r) => fmt(r.applyUnit) },
  { title: '地址', key: 'address', minWidth: 180, ellipsis: { tooltip: true }, render: (r) => fmt(r.address) },
  { title: '纳税人识别号', key: 'taxNo', width: 160, ellipsis: { tooltip: true }, render: (r) => fmt(r.taxNo) },
  { title: '最后登录时间', key: 'lastLoginTime', width: 160, ellipsis: { tooltip: true }, render: (r) => fmt(r.lastLoginTime) },
  { title: '最后登录IP', key: 'lastLoginIp', width: 140, ellipsis: { tooltip: true }, render: (r) => fmt(r.lastLoginIp) }
]

/* ---------------- 重置密码 ---------------- */
async function resetPwd(row) {
  try {
    const data = await request.post('/unit/reset_password', { id: row.id })
    message.success(`客户「${row.name}」密码已重置为 ${data.password}`)
  } catch (e) {
    notifyError(message, e, '重置密码失败')
  }
}
</script>

<template>
  <div class="page-card">
    <n-form size="small" label-placement="left" :show-feedback="false" class="search-form">
      <n-grid :cols="24" :x-gap="12" :y-gap="12">
        <n-form-item-gi :span="6" label="站点">
          <n-select
            v-model:value="filter.siteId"
            placeholder="请选择"
            clearable
            filterable
            :options="siteOptions"
            :disabled="!isSuperAdmin()"
            @update:value="search"
          />
        </n-form-item-gi>
        <n-form-item-gi :span="6" label="姓名">
          <n-input v-model:value="filter.userName" placeholder="请输入" clearable @keyup.enter="search" />
        </n-form-item-gi>
        <n-form-item-gi :span="6" label="联系人手机号">
          <n-input v-model:value="filter.clientTel" placeholder="请输入" clearable @keyup.enter="search" />
        </n-form-item-gi>
        <n-form-item-gi :span="6" label="委托人手机号">
          <n-input v-model:value="filter.entrustTel" placeholder="请输入" clearable @keyup.enter="search" />
        </n-form-item-gi>
        <n-gi :span="6" class="search-btns">
          <n-button type="primary" size="small" @click="search">
            <template #icon><n-icon><SearchIcon /></n-icon></template>
            查询
          </n-button>
          <n-button size="small" @click="reset">
            <template #icon><n-icon><RefreshIcon /></n-icon></template>
            重置
          </n-button>
        </n-gi>
      </n-grid>
    </n-form>
    <n-data-table
      remote
      size="small"
      :columns="columns"
      :data="list"
      :loading="loading"
      :row-key="(row) => row.id"
      :scroll-x="2000"
      max-height="560"
      :pagination="pagination"
    />
  </div>
</template>

<style lang="scss" scoped>
.search-form {
  padding-bottom: 4px;
  border-bottom: 1px dashed #e5e5e5;
  margin-bottom: 4px;
}

.search-btns {
  display: flex;
  gap: 10px;
}

.toolbar {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  margin-bottom: 10px;

  .total-tip {
    font-size: 13px;
    color: #888;
  }
}
</style>
