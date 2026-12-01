(function () {
	'use strict';

	var form = document.querySelector('form#your-profile');
	if (!form) { return; }

	var panels = Array.prototype.slice.call(form.querySelectorAll('[data-branch-assignment], .adc-user-permissions'));
	var accessRows = Array.prototype.slice.call(form.querySelectorAll('tr.adc-user-editor-access-row'));
	if (!panels.length && !accessRows.length) { return; }

	var accessPanel = document.createElement('div');
	accessPanel.className = 'adc-user-editor-access-panel';
	accessPanel.id = 'adc-user-editor-access-panel';

	function movePanel(panel) {
		var row = panel.closest('tr');
		var reason = panel.classList.contains('adc-user-permissions') ? form.querySelector('[name="adc_permissions_reason"]') : null;
		accessPanel.appendChild(panel);
		if (reason) { accessPanel.appendChild(reason.closest('p') || reason); }
		if (row && !row.querySelector('input, select, textarea, button, section, fieldset, div, p')) { row.remove(); }
	}

	panels.forEach(movePanel);
	accessRows.forEach(function (row) {
		if (row.querySelector('[data-branch-assignment], .adc-user-permissions')) { return; }
		var cell = row.querySelector('td');
		if (cell) {
			while (cell.firstChild) { accessPanel.appendChild(cell.firstChild); }
		}
		row.remove();
	});

	var submit = form.querySelector('p.submit');
	form.insertBefore(accessPanel, submit || null);

	var nav = document.createElement('nav');
	nav.className = 'adc-user-editor-tabs';
	nav.setAttribute('aria-label', (window.adcUserEditorTabs && adcUserEditorTabs.profile) || 'User editor sections');
	nav.setAttribute('role', 'tablist');
	var description = document.createElement('p');
	description.className = 'description adc-user-editor-tabs-description';
	nav.appendChild(description);
	var buttons = {};
	[
		{ key: 'profile', label: (window.adcUserEditorTabs && adcUserEditorTabs.profile) || 'Basic profile', description: (window.adcUserEditorTabs && adcUserEditorTabs.profileDescription) || '' },
		{ key: 'access', label: (window.adcUserEditorTabs && adcUserEditorTabs.access) || 'Access and branches', description: (window.adcUserEditorTabs && adcUserEditorTabs.accessDescription) || '' }
	].forEach(function (tab) {
		var button = document.createElement('button');
		button.type = 'button';
		button.className = 'adc-user-editor-tab';
		button.textContent = tab.label;
		button.setAttribute('role', 'tab');
		button.setAttribute('aria-controls', 'your-profile');
		button.dataset.tab = tab.key;
		button.addEventListener('click', function () { activate(tab.key); });
		nav.appendChild(button);
		buttons[tab.key] = { button: button, description: tab.description };
	});
	form.insertBefore(nav, form.firstElementChild);

	var profileNodes = Array.prototype.filter.call(form.children, function (node) {
		return node !== nav && node !== accessPanel && !(node.tagName === 'INPUT' && node.type === 'hidden') && !node.classList.contains('submit');
	});

	function activate(key) {
		var access = key === 'access';
		profileNodes.forEach(function (node) { node.hidden = access; });
		accessPanel.hidden = !access;
		Object.keys(buttons).forEach(function (name) {
			var selected = name === key;
			buttons[name].button.setAttribute('aria-selected', selected ? 'true' : 'false');
			buttons[name].button.tabIndex = selected ? 0 : -1;
		});
		description.textContent = buttons[key].description;
		form.dataset.activeUserTab = key;
		if (window.history && window.history.replaceState) {
			window.history.replaceState(null, '', window.location.pathname + window.location.search + (access ? '#adc-user-access' : ''));
		}
	}

	activate(window.location.hash === '#adc-user-access' ? 'access' : 'profile');
}());
