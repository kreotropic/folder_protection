import Vue from 'vue'
import AdminApp from './components/AdminApp.vue'

document.addEventListener('DOMContentLoaded', () => {
	new Vue({
		render: (h) => h(AdminApp),
	}).$mount('#folder-protection-app')
})
