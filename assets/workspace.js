(() => {
	'use strict';
	const panel = document.querySelector('.slf-run');
	if (!panel) return;
	const start = panel.querySelector('[data-start]');
	const stop = panel.querySelector('[data-stop]');
	const feedback = panel.querySelector('[aria-live]');
	let running = false;
	let busy = false;
	function controls() {
		start.hidden = running;
		start.disabled = busy && !running;
		stop.hidden = !running;
	}
	async function advance() {
		if (busy) return;
		running = true;
		busy = true;
		controls();
		try {
			while (running) {
				const body = new URLSearchParams({action: 'slfree_continue', job: panel.dataset.job, token: panel.dataset.token});
				const response = await fetch(panel.dataset.ajax, {method: 'POST', credentials: 'same-origin', body});
				const message = await response.json();
				if (!response.ok || !message.success) throw new Error(message.data?.message || panel.dataset.failure);
				feedback.textContent = message.data.progress;
				if (!['reading', 'applying', 'undoing'].includes(message.data.state)) {
					window.location.replace(panel.dataset.back);
					return;
				}
				if (running) await new Promise(resolve => window.setTimeout(resolve, 550));
			}
		} catch (error) {
			feedback.textContent = error.message || panel.dataset.failure;
		} finally {
			running = false;
			busy = false;
			controls();
		}
	}
	start.addEventListener('click', advance);
	stop.addEventListener('click', () => { running = false; controls(); });
	controls();
	if (panel.dataset.auto === '1') {
		window.history.replaceState(null, '', panel.dataset.back);
		advance();
	}
})();
