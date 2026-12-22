/*
 * The page of a job that has not ended (views/admin/job_detail.php): polls
 * job_status and adds new output. When the job's status is no longer the one
 * the page was drawn with, the page is asked for again: it says what the
 * status means, what the job found and what can be done next, and loading it
 * starts what follows (a rollout, a publish). #job-detail-config: { job_id,
 * status, offset }.
 *
 * @version 1.1
 */
(function() {
	var outputEl = document.getElementById('job-output');
	var progressEl = document.getElementById('job-progress');
	var CFG = (window.joineryPageData && joineryPageData('job-detail-config')) || {};
	var offset = CFG.offset | 0;

	function poll() {
		smApiPost('job_status', { job_id: CFG.job_id | 0, output_offset: offset })
			.then(function(data) {
				if (!data.success) return;
				if (data.status !== CFG.status) {
					// Not reload(): this page may be the answer to a form.
					window.location.replace('/admin/server_manager/job_detail?job_id=' + (CFG.job_id | 0));
					return;
				}
				if (data.new_output) {
					if (offset === 0 && outputEl.textContent === 'Waiting for output...') {
						outputEl.textContent = '';
					}
					outputEl.textContent += data.new_output;
					offset = data.output_offset;
					outputEl.scrollTop = outputEl.scrollHeight;
				}
				progressEl.textContent = data.current_step;
				setTimeout(poll, 2000);
			})
			.catch(function() {
				setTimeout(poll, 5000);
			});
	}

	setTimeout(poll, 2000);
})();
