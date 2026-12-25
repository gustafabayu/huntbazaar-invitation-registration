import $ from 'jquery';
import * as Vue from 'vue';

import Countdown from './components/Countdown.vue';

window.$ = $;
window.jQuery = $;
window.Vue = Vue;

Vue.component('countdown', Countdown);
