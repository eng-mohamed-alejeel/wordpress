(function () {
	'use strict';

	var root = document.querySelector('[data-branch-assignment]');
	if (!root) { return; }
	var allowed = root.querySelector('[data-branch-allowed]');
	var primary = root.querySelector('[data-branch-primary]');
	var primaryRow = primary ? primary.closest('tr') : null;
	if (!allowed || !primary) { return; }

	function selectedValues() {
		return Array.prototype.map.call(allowed.selectedOptions, function (option) { return option.value; });
	}

	function syncPrimary() {
		var values = selectedValues();
		var current = primary.value;
		var next = values.indexOf(current) >= 0 ? current : (values[0] || '0');
		Array.prototype.forEach.call(primary.options, function (option) {
			option.hidden = option.value !== '0' && values.indexOf(option.value) < 0;
			option.disabled = option.value !== '0' && values.indexOf(option.value) < 0;
		});
		primary.value = next;
		if (primaryRow) { primaryRow.hidden = values.length < 2; }
	}

	allowed.addEventListener('change', syncPrimary);
	primary.addEventListener('change', function () {
		if (primary.value !== '0' && !selectedValues().includes(primary.value)) {
			var option = Array.prototype.find.call(allowed.options, function (candidate) { return candidate.value === primary.value; });
			if (option) { option.selected = true; }
		}
		syncPrimary();
	});
	syncPrimary();
}());
