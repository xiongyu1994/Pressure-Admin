<script setup>
import { Search as SearchIcon, Refresh as RefreshIcon } from '@vicons/ionicons5'
import { notifyError } from '@/utils/apiError'
import { ref, reactive, computed, h, onMounted, watch, onBeforeUnmount } from 'vue'
import { useMessage } from 'naive-ui'
import { NButton, NSwitch, NSpace, NTag, NPopconfirm } from 'naive-ui'
import QRCode from 'qrcode'
import request, { API_BASE } from '@/utils/request'
import { hasPerm } from '@/utils/permission'

const message = useMessage()

/* ---------------- 筛选 ---------------- */
const filters = reactive({
  name: '',
  account: '',
  phone: '',
  unitName: '',
  status: null
})

function resetSearch() {
  filters.name = ''
  filters.account = ''
  filters.phone = ''
  filters.unitName = ''
  filters.status = null
  pagination.page = 1
  load()
}

/* ---------------- 账号数据（服务端分页：system/user/list 支持 page/limit + 筛选） ---------------- */
const list = ref([])
const listLoading = ref(false)
const total = ref(0)

/** 分页配置：limit 始终与界面选择保持一致 */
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
  listLoading.value = true
  try {
    const params = { page: pagination.page, limit: pagination.pageSize }
    if (filters.name) params.name = filters.name
    if (filters.account) params.account = filters.account
    if (filters.phone) params.phone = filters.phone
    if (filters.unitName) params.unitName = filters.unitName
    if (filters.status !== null) params.status = filters.status ? 1 : 0
    if (sortField.value) {
      params.sortField = sortField.value
      params.sortOrder = sortOrder.value
    }
    const data = await request.get('/system/user/list', params)
    list.value = data.list || []
    total.value = data.total || 0
    pagination.itemCount = total.value
  } catch (e) {
    notifyError(message, e, '加载账号列表失败')
  } finally {
    listLoading.value = false
  }
}

/* 服务端排序（表格 remote 模式，仅 id / lastTime 后端支持） */
const sortField = ref('')
const sortOrder = ref('asc')

function handleSorter(state) {
  pagination.page = 1
  if (!state || !state.order || state.order === false) {
    sortField.value = ''
    sortOrder.value = 'asc'
  } else {
    sortField.value = state.columnKey
    sortOrder.value = state.order === 'ascend' ? 'asc' : 'desc'
  }
  load()
}

onMounted(load)

/* ---------------- 表格列 ---------------- */
const columns = [
  {
    title: '操作',
    key: 'actions',
    width: 130,
    render(row) {
      const btns = []
      if (hasPerm('system:user:edit')) {
        btns.push(
          h(
            NButton,
            { size: 'tiny', type: 'primary', quaternary: true, onClick: () => openModal(row) },
            { default: () => '编辑' }
          )
        )
      }
      if (hasPerm('system:user:delete')) {
        btns.push(
          h(
            NPopconfirm,
            { onPositiveClick: () => removeRow(row) },
            {
              trigger: () =>
                h(NButton, { size: 'tiny', type: 'error', quaternary: true }, { default: () => '删除' }),
              default: () => `确定删除账号「${row.name}」吗？`
            }
          )
        )
      }
      return h(NSpace, { size: 4 }, { default: () => btns })
    }
  },
  { title: 'ID', key: 'id', width: 70, sorter: 'default' },
  {
    title: '状态',
    key: 'status',
    width: 80,
    render(row) {
      return h(NSwitch, {
        value: row.status,
        size: 'small',
        loading: row._statusLoading,
        disabled: !hasPerm('system:user:status'),
        onUpdateValue: (v) => toggleStatus(row, v)
      })
    }
  },
  { title: '姓名', key: 'name', width: 110, ellipsis: { tooltip: true } },
  { title: '账号', key: 'account', width: 120, ellipsis: { tooltip: true } },
  { title: '手机号', key: 'phone', width: 120, ellipsis: { tooltip: true } },
  { title: '单位名称', key: 'unitName', minWidth: 180, ellipsis: { tooltip: true } },
  { title: '站点', key: 'site', width: 170,resizable: true, ellipsis: { tooltip: true }, render: (r) => r.site || '/' },
  {
    title: '身份',
    key: 'identity',
    width: 100,
    render(row) {
      const typeMap = { 超级管理员: 'error', 管理员: 'error', 录入人员: 'info', 检验人员: 'success', 审核员: 'warning', 打印人员: 'default', 录入审核: 'primary' }
      return h(
        NTag,
        { size: 'small', bordered: false, type: typeMap[row.identity] || 'default' },
        { default: () => row.identity }
      )
    }
  },
  {
    title: '签名',
    key: 'sign',
    width: 70,
    render(row) {
      return row.sign
        ? h(NTag, { size: 'small', bordered: false, type: 'success' }, { default: () => '已上传' })
        : h(NTag, { size: 'small', bordered: false }, { default: () => '未上传' })
    }
  },
  { title: '最后登录时间', key: 'lastTime', width: 160, sorter: 'default', ellipsis: { tooltip: true } },
  { title: '最后登录IP', key: 'lastIp', width: 140, ellipsis: { tooltip: true } }
]

/* ---------------- 状态启停（system/user/status 接口） ---------------- */
async function toggleStatus(row, v) {
  row._statusLoading = true
  try {
    await request.post('/system/user/status', { id: row.id, status: v ? 1 : 0 })
    row.status = v
    message.success(`账号「${row.name}」已${v ? '启用' : '停用'}`)
  } catch (e) {
    notifyError(message, e, '操作失败')
  } finally {
    row._statusLoading = false
  }
}

/* ---------------- 新增 / 编辑弹窗 ---------------- */
const showModal = ref(false)
const saving = ref(false)
const editingId = ref(null)
/** 是否「新增」入口打开（与 editingId 区分：新增时点上传签名会先自动保存拿到 id，但界面仍按新增展示） */
const isNew = ref(false)

/** 身份选项（对齐参考系统） */
const IDENTITIES = ['超级管理员', '管理员', '录入人员', '检验人员', '审核员', '打印人员', '录入审核']
/** 超级管理员不绑定站点，可查看所有站点数据 */
const isSuperAdmin = computed(() => form.identity === '超级管理员')
/** 站点选项：从站点管理读取开启状态的站点（接口已按当前账号站点过滤），值为站点 id */
const siteOptions = ref([])

async function loadSites() {
  try {
    const data = await request.get('/system/site/list', { page: 1, limit: 200, status: 1 })
    const opts = (data.list || [])
      .filter((s) => s && s.id)
      .map((s) => ({ label: s.name, value: s.id }))
    if (opts.length) siteOptions.value = opts
  } catch {}
}

loadSites()

const form = reactive({
  account: '',
  password: '',
  password2: '',
  name: '',
  phone: '',
  unitName: '',
  siteId: null,
  identity: '检验人员',
  sign: '',
  status: false
})

function openModal(row) {
  isNew.value = !row
  if (row) {
    editingId.value = row.id
    Object.assign(form, {
      account: row.account,
      password: '',
      password2: '',
      name: row.name,
      phone: row.phone,
      unitName: row.unitName,
      siteId: row.siteId || null,
      identity: row.identity,
      sign: row.signImg || '',
      status: !!row.status
    })
  } else {
    editingId.value = null
    Object.assign(form, { account: '', password: '', password2: '', name: '', phone: '', unitName: '', siteId: null, identity: '检验人员', sign: '', status: false })
  }
  showModal.value = true
}

/**
 * 提交表单（新增或更新）。成功返回 'add' / 'update'，失败返回 false。
 * 新增成功会写入 editingId，供后续「上传签名」等需要账号 id 的操作使用。
 */
async function persist() {
  if (!form.account || !form.name) {
    message.warning('请填写账号和姓名')
    return false
  }
  if (!form.identity) {
    message.warning('请选择身份')
    return false
  }
  if (!form.siteId && !isSuperAdmin.value) {
    message.warning('请选择站点')
    return false
  }
  const common = {
    name: form.name,
    phone: form.phone,
    unitName: form.unitName,
    siteId: isSuperAdmin.value ? 0 : form.siteId,
    site: isSuperAdmin.value ? '' : (siteOptions.value.find((s) => s.value === form.siteId)?.label || ''),
    identity: form.identity,
    sign: form.sign,
    status: form.status ? 1 : 0
  }
  saving.value = true
  try {
    if (!editingId.value) {
      if (!form.password) {
        message.warning('请填写密码')
        return false
      }
      if (form.password !== form.password2) {
        message.warning('两次输入的密码不一致')
        return false
      }
      const data = await request.post('/system/user/add', {
        account: form.account,
        password: form.password,
        ...common
      })
      const newId = data && data.id ? data.id : null
      if (newId) {
        editingId.value = newId
        // 新增成功后清空密码，避免再提交 update 时重复改密
        form.password = ''
        form.password2 = ''
      }
      return 'add'
    }
    const payload = { id: editingId.value, ...common }
    if (form.password) payload.password = form.password
    await request.post('/system/user/update', payload)
    return 'update'
  } catch (e) {
    notifyError(message, e, '保存失败')
    return false
  } finally {
    saving.value = false
  }
}

async function save() {
  const r = await persist()
  if (!r) return
  message.success(r === 'add' ? '新增账号成功' : '修改成功')
  showModal.value = false
  await load()
}

async function removeRow(row) {
  try {
    await request.post('/system/user/delete', { id: row.id })
    message.success('删除成功')
    await load()
  } catch (e) {
    notifyError(message, e, '删除失败')
  }
}

/* ---------------- 手机扫码签名（参照委托单签名，签名将用于 C 端安全阀报告） ---------------- */
const signShow = ref(false)
const signUrl = ref('')
const qrData = ref('')
const signLoading = ref(false)
let signTimer = null

/** 弹窗内签名预览地址 */
const signPreviewUrl = computed(() =>
  form.sign ? API_BASE + '/' + String(form.sign).replace(/^\/+/, '') : ''
)

async function openSignModal() {
  // 签名二维码绑定已保存账号的 id；新增尚未保存时，先自动保存拿到 id 再扫码。
  if (!editingId.value) {
    const r = await persist()
    if (!r) return   // 校验未通过或保存失败，persist 已给出提示
    message.info('账号已自动保存，请扫码完成签名')
    isNew.value = false   // 已落库：标题转「编辑系统账号」，隐藏密码框、锁定账号
    await load()     // 列表同步出现新账号
  }
  signUrl.value = ''
  qrData.value = ''
  signShow.value = true
  signLoading.value = true
  request
    .get('/system/user/sign_qrcode', { id: editingId.value })
    .then(async (data) => {
      signUrl.value = data.url
      await refreshQr()
      stopSignPoll()
      signTimer = setInterval(() => checkUserSign(false), 3000)
    })
    .catch((e) => {
      notifyError(message, e, '获取签名二维码失败')
      signShow.value = false
    })
    .finally(() => {
      signLoading.value = false
    })
}

/** 二维码内容可手改（如把 localhost 换成电脑局域网 IP），改完重新生成 */
async function refreshQr() {
  if (!signUrl.value) return
  try {
    qrData.value = await QRCode.toDataURL(signUrl.value, { width: 260, margin: 1 })
  } catch {
    qrData.value = ''
  }
}

async function checkUserSign(manual) {
  if (!editingId.value) return
  try {
    const data = await request.get('/system/user/sign_status', { id: editingId.value })
    if (data.signed) {
      stopSignPoll()
      form.sign = data.signImg || ''
      message.success('账号「' + form.name + '」已完成手机签名')
      signShow.value = false
    } else if (manual) {
      message.info('尚未收到手机签名，请在手机上完成签名提交')
    }
  } catch (e) {
    if (manual) notifyError(message, e, '查询签名状态失败')
  }
}

function stopSignPoll() {
  if (signTimer) {
    clearInterval(signTimer)
    signTimer = null
  }
}

watch(signShow, (v) => {
  if (!v) stopSignPoll()
})
onBeforeUnmount(stopSignPoll)
</script>

<template>
  <div class="page-card">
    <n-form size="small" :show-feedback="false" label-placement="left" class="search-form">
      <n-grid :cols="24" :x-gap="12" :y-gap="12">
        <n-form-item-gi :span="8" label="姓名">
          <n-input v-model:value="filters.name" placeholder="请输入" clearable @keyup.enter="load" />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="账号">
          <n-input v-model:value="filters.account" placeholder="请输入" clearable @keyup.enter="load" />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="手机号">
          <n-input v-model:value="filters.phone" placeholder="请输入" clearable @keyup.enter="load" />
        </n-form-item-gi>
        <n-form-item-gi :span="8" label="单位名称">
          <n-input v-model:value="filters.unitName" placeholder="请输入" clearable @keyup.enter="load" />
        </n-form-item-gi>
        <n-form-item-gi :span="6" label="状态">
          <n-select
            v-model:value="filters.status"
            :options="[
              { label: '全部', value: null },
              { label: '启用', value: true },
              { label: '停用', value: false }
            ]"
          />
        </n-form-item-gi>
        <n-gi :span="8" class="search-btns">
          <n-button type="primary" size="small" @click="load">
            <template #icon><n-icon><SearchIcon /></n-icon></template>
            查询
          </n-button>
          <n-button size="small" @click="resetSearch">
            <template #icon><n-icon><RefreshIcon /></n-icon></template>
            重置
          </n-button>
        </n-gi>
      </n-grid>
    </n-form>

    <div class="toolbar">
      <n-button size="small" type="primary" v-perm="'system:user:add'" @click="openModal(null)">新增</n-button>
    </div>

    <n-data-table
      remote
      :columns="columns"
      :data="list"
      :loading="listLoading"
      :scroll-x="1400"
      :row-key="(r) => r.id"
      size="small"
      :pagination="pagination"
      @update:sorter="handleSorter"
    />

    <n-modal
      v-model:show="showModal"
      preset="card"
      :title="isNew ? '新增系统账号' : '编辑系统账号'"
      style="width: 700px"
    >
      <n-form label-placement="left" label-width="90" size="small">
        <n-grid :cols="2" :x-gap="16">
          <n-form-item-gi label="账号" required>
            <n-input v-model:value="form.account" :disabled="!isNew" placeholder="请输入" />
          </n-form-item-gi>
          <n-form-item-gi v-if="isNew" label="密码" required>
            <n-input v-model:value="form.password" type="password" show-password-on="click" placeholder="请输入" />
          </n-form-item-gi>
          <n-form-item-gi v-if="isNew" label="重复密码" required>
            <n-input v-model:value="form.password2" type="password" show-password-on="click" placeholder="请输入" />
          </n-form-item-gi>
          <n-form-item-gi label="姓名" required>
            <n-input v-model:value="form.name" placeholder="请输入" />
          </n-form-item-gi>
          <n-form-item-gi label="手机号">
            <n-input v-model:value="form.phone" placeholder="请输入" />
          </n-form-item-gi>
          <n-form-item-gi label="单位名称">
            <n-input v-model:value="form.unitName" placeholder="请输入" />
          </n-form-item-gi>
          <n-form-item-gi label="身份" required>
            <n-select v-model:value="form.identity" placeholder="请选择" :options="IDENTITIES.map((v) => ({ label: v, value: v }))" />
          </n-form-item-gi>
          <n-form-item-gi v-if="isSuperAdmin" label="站点">
            <n-tag type="error" :bordered="false">全部站点（可查看所有站点数据）</n-tag>
          </n-form-item-gi>
          <n-form-item-gi v-else label="站点" required>
            <n-select v-model:value="form.siteId" :options="siteOptions" placeholder="请选择站点" />
          </n-form-item-gi>
          <n-form-item-gi label="状态">
            <n-switch v-model:value="form.status" size="medium">
              <template #unchecked>OFF</template>
            </n-switch>
          </n-form-item-gi>
          <n-form-item-gi label="签名">
            <div class="sign-field">
              <div class="sign-box">
                <img v-if="signPreviewUrl" :src="signPreviewUrl" class="sign-preview" alt="签名" />
                <span v-else class="sign-empty">暂无签名</span>
              </div>
              <!-- <n-button size="tiny" quaternary type="primary" @click="openSignModal">
                {{ signPreviewUrl ? '重新签名' : '上传签名' }}
              </n-button> -->
              <n-button v-if="!signPreviewUrl" size="tiny" quaternary type="primary" @click="openSignModal">
                上传签名
              </n-button>
            </div>
          </n-form-item-gi>
        </n-grid>
      </n-form>
      <template #footer>
        <div style="display: flex; justify-content: flex-end; gap: 10px">
          <n-button @click="showModal = false">取消</n-button>
          <n-button type="primary" :loading="saving" @click="save">确认提交</n-button>
        </div>
      </template>
    </n-modal>

    <!-- 手机扫码签名（账号签名，用于 C 端安全阀报告展示） -->
    <n-modal v-model:show="signShow" preset="card" title="手机扫码签名" style="width: 420px">
      <n-spin :show="signLoading">
        <div class="sign-body">
          <div class="sign-tip">
            账号：<b>{{ form.name }}</b>
            <span v-if="form.unitName">（{{ form.unitName }}）</span>
          </div>
          <div class="qr-wrap">
            <img v-if="qrData" :src="qrData" alt="签名二维码" class="qr-img" />
            <n-empty v-else description="二维码生成中…" style="padding: 40px 0" />
          </div>
          <div class="sign-tip">二维码地址（手机无法访问时可把 localhost 改成电脑局域网 IP，改完自动重新生成）</div>
          <n-input v-model:value="signUrl" size="small" @update:value="refreshQr" />
          <div class="sign-tip sign-hint">
            请使用手机微信「扫一扫」扫描二维码，在手机上完成手写签名并提交；签名完成后本弹窗自动关闭，
            该签名将用于 C 端安全阀报告展示（已有签名可重新扫码覆盖）。
          </div>
        </div>
      </n-spin>
      <template #footer>
        <div style="display: flex; justify-content: flex-end; gap: 10px">
          <n-button @click="signShow = false">关闭</n-button>
          <n-button type="primary" @click="checkUserSign(true)">刷新签名状态</n-button>
        </div>
      </template>
    </n-modal>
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
  margin: 10px 0;
}

.sign-field {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  max-width: 100%;

  .sign-box {
    width: 130px;
    height: 42px;
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
  }

  .sign-preview {
    max-width: 100%;
    max-height: 100%;
    object-fit: contain;
  }

  .sign-empty {
    font-size: 12px;
    color: #bbb;
  }
}

.sign-body {
  .sign-tip {
    font-size: 13px;
    color: #666;
    margin-bottom: 8px;

    b {
      color: #333;
    }
  }

  .qr-wrap {
    display: flex;
    justify-content: center;
    margin-bottom: 10px;

    .qr-img {
      width: 260px;
      height: 260px;
    }
  }

  .sign-hint {
    color: #999;
    line-height: 1.7;
    margin-top: 10px;
  }
}
</style>
