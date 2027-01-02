import $ from 'jquery';
import { createApp, h } from 'vue';

import Countdown from './components/Countdown.vue';
import TickBridge from './components/TickBridge.vue';

window.$ = $;
window.jQuery = $;

// jQuery tick scheduler bridge
// Provides a reactive interval that syncs state between jQuery and Vue
// Usage: const unsubscribe = tickScheduler(intervalMs, callback);
// Call unsubscribe() to cleanup (clearInterval)
window.tickScheduler = function (intervalMs, callback) {
  var timer = setInterval(callback, intervalMs);
  return function () {
    clearInterval(timer);
  };
};

function mountCountdown(element) {
  createApp({
    render: () => h(Countdown, {
      targetDate: element.dataset.targetDate,
      serverNow: element.dataset.serverNow || null,
    }),
  })
    .component('countdown', Countdown)
    .component('tick-bridge', TickBridge)
    .mount(element);
}

$(function () {
  document.querySelectorAll('[data-countdown-root]').forEach(function (element) {
    mountCountdown(element);
  });
});
