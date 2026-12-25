<script setup>
import { ref, computed } from 'vue'

const props = defineProps({
  targetDate: {
    type: String,
    required: true
  }
})

const now = ref(Date.now)
const remaining = computed(() => {
  const target = new Date(props.targetDate).getTime()
  const diff = target - now.value
  if (diff < 0) return 'Expired'

  const days = Math.floor(diff / 86400000)
  const hours = Math.floor((diff % 86400000) / 3600000)
  const mins = Math.floor((diff % 3600000) / 60000)
  const secs = Math.floor((diff % 60000) / 1000)

  return `${days}d ${hours}h ${mins}m ${secs}s`
})
</script>

<template>
  <div v-if="remaining !== 'Expired'" class="countdown">
    <span>{{ remaining }}</span>
  </div>
  <div v-else class="expired">Event held</div>
</template>