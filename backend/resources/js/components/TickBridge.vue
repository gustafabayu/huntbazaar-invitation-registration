<script setup>
import { onBeforeUnmount, reactive, watch } from 'vue'

const props = defineProps({
  intervalMs: {
    type: Number,
    required: true
  },
  immediate: {
    type: Boolean,
    default: true
  }
})

// Reactive state exposed to jQuery
var state = reactive({
  running: false,
  ticks: 0
})

// Triggered immediately if prop set
if (props.immediate) {
  state.running = true
  state.ticks++
}

// jQuery tick scheduler integration
// One setInterval, proper cleanup via onBeforeUnmount
var timer = null

function tick() {
  state.ticks++
}

function startTick() {
  if (!timer) {
    timer = window.tickScheduler(props.intervalMs, tick)
    state.running = true
  }
}

function stopTick() {
  if (timer) {
    timer()
    timer = null
    state.running = false
  }
}

// Start on mount
if (props.immediate) {
  startTick()
}

// Watch interval changes
watch(() => props.intervalMs, () => {
  stopTick()
  if (props.immediate) {
    startTick()
  }
})

// Cleanup on unmount
onBeforeUnmount(() => {
  stopTick()
})
</script>

<template>
  <div class="tick-bridge">
    <span data-attr="ticks">{{ state.ticks }}</span>
    <span data-attr="running">{{ state.running ? 'on' : 'off' }}</span>
  </div>
</template>
