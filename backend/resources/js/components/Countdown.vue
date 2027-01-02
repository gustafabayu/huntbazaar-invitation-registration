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

// Anchor the countdown to the server timestamp and advance it from a
// monotonic elapsed clock. Browser-clock tampering cannot move the starting
// point or the elapsed time. Authorization is always enforced server-side
// (InvitationResolver + RegisterInvitee); the countdown is a display estimate.
const parsedServerNow = props.serverNow ? new Date(props.serverNow).getTime() : Number.NaN
const serverBase = Number.isFinite(parsedServerNow) ? parsedServerNow : Date.now()
const targetMs = new Date(props.targetDate).getTime()

const readClock = () => (
  typeof performance !== 'undefined' && typeof performance.now === 'function'
    ? performance.now()
    : Date.now()
)

const clockStart = readClock()
const now = ref(serverBase)

let unsubscribe = null

const isExpired = (at) => !Number.isFinite(targetMs) || targetMs - at <= 0

function stop() {
  if (unsubscribe) {
    unsubscribe()
    unsubscribe = null
  }
}

function start() {
  if (isExpired(now.value)) {
    return
  }

  const tick = () => {
    now.value = serverBase + (readClock() - clockStart)
    if (isExpired(now.value)) {
      stop()
    }
  }

  if (typeof window.tickScheduler === 'function') {
    unsubscribe = window.tickScheduler(TICK_MS, tick)
  } else {
    const timer = setInterval(tick, TICK_MS)
    unsubscribe = () => clearInterval(timer)
  }
}

start()

onUnmounted(stop)

const remaining = computed(() => {
  const diff = targetMs - now.value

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
  <div v-if="remaining" class="countdown" role="timer" aria-live="off" aria-label="Time remaining until registration closes">
    <span>{{ remaining.days }}d {{ remaining.hours }}h {{ remaining.mins }}m {{ remaining.secs }}s</span>
  </div>
  <div v-else class="closed" role="status">
    Registration closed
  </div>
</template>
