<script setup>
import { ref, computed, onUnmounted } from 'vue'

const props = defineProps({
  targetDate: {
    type: String,
    required: true
  },
  serverNow: {
    type: String,
    required: false,
    default: null
  }
})

const TICK_MS = 1000

// Anchor the client estimate to the server timestamp so browser-clock
// tampering cannot affect the starting point. Authorization is always
// enforced server-side (InvitationResolver + RegisterInvitee); the
// countdown is a display estimate only.
const now = ref(props.serverNow ? new Date(props.serverNow).getTime() : Date.now())

let unsubscribe = null

if (typeof window.tickScheduler === 'function') {
  unsubscribe = window.tickScheduler(TICK_MS, () => {
    now.value = Date.now()
  })
} else {
  const timer = setInterval(() => {
    now.value = Date.now()
  }, TICK_MS)
  unsubscribe = () => clearInterval(timer)
}

onUnmounted(() => {
  if (unsubscribe) {
    unsubscribe()
    unsubscribe = null
  }
})

const remaining = computed(() => {
  const target = new Date(props.targetDate).getTime()
  const diff = target - now.value

  if (diff <= 0 || !Number.isFinite(diff)) {
    return null
  }

  return {
    days: Math.floor(diff / 86400000),
    hours: Math.floor((diff % 86400000) / 3600000),
    mins: Math.floor((diff % 3600000) / 60000),
    secs: Math.floor((diff % 60000) / 1000),
  }
})
</script>

<template>
  <div v-if="remaining" class="countdown" aria-live="polite">
    <span>{{ remaining.days }}d {{ remaining.hours }}h {{ remaining.mins }}m {{ remaining.secs }}s</span>
  </div>
  <div v-else class="closed">
    Registration closed
  </div>
</template>
