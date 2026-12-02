/**
 * Media Folders & AI Alt Text — AI generation behaviour.
 *
 * 1. Per-image "Generate alt text" button (attachment edit screen
 *    and media modal): calls the AJAX endpoint, which saves the alt
 *    text server-side, then reflects it into any visible alt field.
 * 2. Bulk tool: fetches the IDs of images missing alt text, then
 *    processes them in batches of 5 with a progress bar. Per-image
 *    failures are logged in the UI; a fatal API error (no key,
 *    invalid key, rate limit) or a failed request stops the run.
 */
(function ($) {
	'use strict';

	var data = window.MedifoaiAiData || { ajaxUrl: '', nonce: '', strings: {} };

	function post(action, payload) {
		var body = $.extend(
			{
				action: action,
				nonce: data.nonce
			},
			payload || {}
		);
		return $.ajax({
			url: data.ajaxUrl,
			method: 'POST',
			data: body,
			dataType: 'json'
		});
	}

	function errorMessage(response) {
		if (response && response.data && response.data.message) {
			return response.data.message;
		}
		return data.strings.requestError || 'The request failed.';
	}

	/* 1: per-image generation (delegated: works in the media modal). */
	$(document).on('click', '.medifoai-generate-alt', function () {
		var $button = $(this);
		var $status = $button.siblings('.medifoai-generate-status').first();
		var attachmentId = $button.data('attachment-id');

		$button.prop('disabled', true);
		$status.text(data.strings.generating || 'Generating…');

		post('medifoai_generate_alt', { attachment_id: attachmentId })
			.done(function (response) {
				if (response && response.success) {
					var alt = response.data.alt;
					$status.text(data.strings.generated || 'Alt text generated and saved.');
					/* Reflect into any visible alt text field. */
					var selectors = [
						'#attachment-details-two-column-alt-text',
						'#attachment-details-alt-text',
						'#attachment_alt',
						'input[name="attachments[' + attachmentId + '][image_alt]"]',
						'textarea[name="attachments[' + attachmentId + '][image_alt]"]'
					];
					$.each(selectors, function (i, selector) {
						var $field = $(selector);
						if ($field.length) {
							$field.val(alt).trigger('change');
						}
					});
				} else {
					$status.text((data.strings.failed || 'Generation failed:') + ' ' + errorMessage(response));
				}
			})
			.fail(function () {
				$status.text((data.strings.failed || 'Generation failed:') + ' ' + (data.strings.requestError || ''));
			})
			.always(function () {
				$button.prop('disabled', false);
			});
	});

	/* 2: bulk tool. */
	$(function () {
		var $runButton = $('#medifoai-bulk-generate');
		if (!$runButton.length) {
			return;
		}

		var $status = $('#medifoai-bulk-status');
		var $wrap = $('#medifoai-bulk-progress-wrap');
		var $bar = $('#medifoai-bulk-progress');
		var $progressText = $('#medifoai-bulk-progress-text');
		var $log = $('#medifoai-bulk-log');

		function logFailure(text) {
			$log.append($('<li></li>').text(text));
		}

		function updateProgress(done, total) {
			var pct = total > 0 ? Math.round((done / total) * 100) : 100;
			$bar.css('width', pct + '%');
			$progressText.text(done + ' ' + (data.strings.ofTotal || 'of') + ' ' + total);
		}

		function processBatch(ids, index, total, state) {
			if (state.stopped || index >= ids.length) {
				$status.text(
					state.stopped
						? (data.strings.stopped || 'Stopped because of an error:') + ' ' + state.stopReason
						: data.strings.done || 'Done.'
				);
				$runButton.prop('disabled', false);
				return;
			}

			var batch = ids.slice(index, index + 5);
			post('medifoai_bulk_batch', { ids: batch })
				.done(function (response) {
					if (!response || !response.success) {
						state.stopped = true;
						state.stopReason = errorMessage(response);
						processBatch(ids, index, total, state);
						return;
					}
					$.each(response.data.results, function (i, result) {
						if (!result.success) {
							logFailure('#' + result.id + ': ' + result.message);
							if (result.fatal) {
								state.stopped = true;
								state.stopReason = result.message;
							}
						}
					});
					updateProgress(Math.min(index + batch.length, total), total);
					processBatch(ids, index + batch.length, total, state);
				})
				.fail(function () {
					state.stopped = true;
					state.stopReason = data.strings.requestError || 'The request failed.';
					processBatch(ids, index, total, state);
				});
		}

		$runButton.on('click', function () {
			$runButton.prop('disabled', true);
			$status.text(data.strings.working || 'Working…');
			$log.empty();

			post('medifoai_get_missing_ids')
				.done(function (response) {
					if (!response || !response.success) {
						$status.text((data.strings.failed || 'Generation failed:') + ' ' + errorMessage(response));
						$runButton.prop('disabled', false);
						return;
					}
					var ids = response.data.ids || [];
					if (!ids.length) {
						$status.text(data.strings.done || 'Done.');
						$runButton.prop('disabled', false);
						return;
					}
					$wrap.show();
					updateProgress(0, ids.length);
					processBatch(ids, 0, ids.length, { stopped: false, stopReason: '' });
				})
				.fail(function () {
					$status.text((data.strings.failed || 'Generation failed:') + ' ' + (data.strings.requestError || ''));
					$runButton.prop('disabled', false);
				});
		});
	});
})(jQuery);
