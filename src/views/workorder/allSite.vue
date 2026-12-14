<script setup>
/** 全站点已完成（仅超级管理员可见）：同已完成页，多站点筛选与站点列 */
import WorkorderTable from '@/components/workorder/WorkorderTable.vue'
</script>

<template>
  <WorkorderTable status="done" :show-inspector="true" :batch-print="true" :show-site="true" />
</template>
