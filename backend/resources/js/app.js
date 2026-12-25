import $ from 'jquery';
import * as Vue from 'vue';

import Countdown from './components/Countdown.vue';
import TickBridge from './components/TickBridge.vue';

import Countdown from './components/Countdown.vue';
import TickBridge from './components/TickBridge.vue';

window.$ = $;
window.jQuery = $;
window.Vue = Vue;

Vue.component('countdown', Countdown);
Vue.component('tick-bridge', TickBridge);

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

Vue.component('countdown', Countdown);
Vue.component('tick-bridge', TickBridge);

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