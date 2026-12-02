/**
 * Media Folders & AI Alt Text — folder UI behaviour.
 *
 * The folder sidebar itself is server-rendered and positioned
 * with CSS; this script does not move it. It only:
 * 1. Adds the bulk-action target folder <select>.
 * 2. Confirms folder deletion.
 * 3. Adds a folder filter dropdown to the media modal (grid view)
 *    using the standard media-views extension points, fully guarded
 *    so any failure is silent and the modal keeps working.
 */
(function ($) {
	'use strict';

	var data = window.MedifoaiFoldersData || { folders: [], strings: {} };

	/* 1 + 2: list view only (the list table form must exist). */
	$(function () {
		var $form = $('#posts-filter');

		/* Target-folder select for the "Assign to Folder" bulk action. */
		if ($form.length) {
			var $bulk = $form.find('.bulkactions').first();
			if ($bulk.length) {
				var options = '<option value="">' + data.strings.selectFolder + '</option>';
				options += '<option value="0">' + data.strings.uncategorized + '</option>';
				$.each(data.folders, function (i, folder) {
					var prefix = '';
					for (var d = 0; d < folder.depth; d++) {
						prefix += '— ';
					}
					options += '<option value="' + folder.id + '">' + prefix + $('<span>').text(folder.name).html() + '</option>';
				});
				var $select = $(
					'<select name="medifoai_target_folder" id="medifoai-target-folder-select">' + options + '</select>'
				);
				$bulk.append($select);
			}
		}

		/* Confirm before deleting a folder. */
		$(document).on('submit', '.medifoai-delete-folder-form', function () {
			return window.confirm(data.strings.confirmDelete || 'Delete this folder?');
		});
	});

	/* 3: media modal (grid) folder filter. */
	try {
		if (
			typeof wp !== 'undefined' &&
			wp.media &&
			wp.media.view &&
			wp.media.view.AttachmentFilters &&
			wp.media.view.AttachmentsBrowser &&
			typeof _ !== 'undefined'
		) {
			var MedifoaiFolderFilter = wp.media.view.AttachmentFilters.extend({
				id: 'medifoai-folder-filter',

				createFilters: function () {
					var filters = {};

					filters.all = {
						text: data.strings.allFolders || 'All Folders',
						props: { medifoai_folder: 'all' },
						priority: 5
					};
					filters.uncategorized = {
						text: data.strings.uncategorized || 'Uncategorized',
						// Explicit non-falsy sentinel: a '0' value is
						// dropped/coerced in the props -> AJAX query
						// pipeline, so the server never saw the
						// Uncategorized selection. The PHP handler maps
						// 'uncategorized' to the NOT EXISTS clause.
						props: { medifoai_folder: 'uncategorized' },
						priority: 6
					};
					_.each(data.folders, function (folder) {
						var prefix = '';
						for (var d = 0; d < folder.depth; d++) {
							prefix += '— ';
						}
						filters['folder-' + folder.id] = {
							text: prefix + folder.name,
							props: { medifoai_folder: String(folder.id) },
							priority: 10
						};
					});

					this.filters = filters;
				}
			});

			var MedifoaiAttachmentsBrowser = wp.media.view.AttachmentsBrowser;
			wp.media.view.AttachmentsBrowser = MedifoaiAttachmentsBrowser.extend({
				createToolbar: function () {
					MedifoaiAttachmentsBrowser.prototype.createToolbar.apply(this, arguments);
					this.toolbar.set(
						'medifoaiFolderFilter',
						new MedifoaiFolderFilter({
							controller: this.controller,
							model: this.collection.props,
							priority: -75
						}).render()
					);
				}
			});
		}
	} catch (e) {
		/* The modal filter is a progressive enhancement; ignore failures. */
	}
})(jQuery);
