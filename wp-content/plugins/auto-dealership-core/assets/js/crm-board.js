(function () {
	'use strict';

	var cfg = window.adcCrmBoard || {};
	var statusNode;
	var boardNode;
	var activeCard = null;
	var touch = null;
	var autoScrollFrame = 0;
	var autoScrollVelocity = 0;
	var autoScrollTrack = null;

	function board() {
		boardNode = boardNode || document.querySelector('.adc-crm-board');
		return boardNode;
	}

	function boardTrack() {
		var root = board();
		return root ? root.querySelector('.adc-crm-board-track') : null;
	}

	function announce(message, type) {
		statusNode = statusNode || document.querySelector('[data-crm-board-status]');
		if (statusNode) {
			statusNode.textContent = message;
			statusNode.classList.toggle('notice-error', type === 'error');
			statusNode.classList.toggle('is-success', type === 'success');
		}
	}

	function allowedStages(card) {
		try {
			var stages = JSON.parse(card.dataset.allowed || '[]');
			return Array.isArray(stages) ? stages : [];
		} catch (error) {
			return null;
		}
	}

	function stageName(stage) {
		if (cfg.stageLabels && cfg.stageLabels[stage]) {
			return String(cfg.stageLabels[stage]);
		}
		var name = document.querySelector('[data-lead-stage="' + stage + '"] .adc-crm-stage-name');
		return name ? name.textContent.trim() : stage;
	}

	function updateCounts() {
		document.querySelectorAll('[data-lead-stage]').forEach(function (column) {
			var count = column.querySelectorAll('[data-lead-card]').length;
			var node = column.querySelector('[data-stage-count]');
			if (node) {
				node.textContent = String(count);
			}
		});
	}

	function stopAutoScroll() {
		autoScrollVelocity = 0;
		autoScrollTrack = null;
		if (autoScrollFrame) {
			window.cancelAnimationFrame(autoScrollFrame);
			autoScrollFrame = 0;
		}
	}

	function autoScrollTick() {
		if (!activeCard || !autoScrollTrack || !autoScrollVelocity) {
			autoScrollFrame = 0;
			return;
		}
		var before = autoScrollTrack.scrollLeft;
		autoScrollTrack.scrollLeft += autoScrollVelocity;
		if (before === autoScrollTrack.scrollLeft) {
			stopAutoScroll();
			return;
		}
		autoScrollFrame = window.requestAnimationFrame(autoScrollTick);
	}

	function updateAutoScroll(clientX) {
		if (!activeCard) {
			stopAutoScroll();
			return;
		}
		var track = boardTrack();
		if (!track) {
			return;
		}
		var rect = track.getBoundingClientRect();
		var edge = Math.min(80, Math.max(48, rect.width * 0.08));
		var velocity = 0;
		if (clientX <= rect.left + edge) {
			velocity = -Math.max(4, Math.min(18, Math.ceil((rect.left + edge - clientX) / 4)));
		} else if (clientX >= rect.right - edge) {
			velocity = Math.max(4, Math.min(18, Math.ceil((clientX - (rect.right - edge)) / 4)));
		}
		autoScrollTrack = track;
		autoScrollVelocity = velocity;
		if (velocity && !autoScrollFrame) {
			autoScrollFrame = window.requestAnimationFrame(autoScrollTick);
		}
		if (!velocity && autoScrollFrame) {
			window.cancelAnimationFrame(autoScrollFrame);
			autoScrollFrame = 0;
		}
	}

	document.addEventListener('click', function (event) {
		var toggle = event.target.closest && event.target.closest('[data-collapse-stage]');
		if (!toggle) {
			return;
		}
		var column = toggle.closest('[data-lead-stage]');
		if (!column) {
			return;
		}
		var collapsed = column.classList.toggle('is-collapsed');
		toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
		toggle.textContent = collapsed ? 'عرض' : 'طي';
	});

	function markTargets(card) {
		var allowed = allowedStages(card) || [];
		var root = board();
		if (root) {
			root.classList.add('is-dragging-active');
		}
		document.querySelectorAll('[data-lead-stage]').forEach(function (column) {
			column.classList.toggle('is-valid-target', allowed.indexOf(column.dataset.leadStage) >= 0);
		});
	}

	function clearTargets() {
		stopAutoScroll();
		var root = board();
		if (root) {
			root.classList.remove('is-dragging-active');
		}
		document.querySelectorAll('[data-lead-stage]').forEach(function (column) {
			column.classList.remove('is-valid-target', 'is-over');
		});
	}

	function askKeyboardStage(card) {
		return new Promise(function (resolve) {
			var allowed = allowedStages(card) || [];
			if (!allowed.length) {
				resolve('');
				return;
			}
			if (typeof HTMLDialogElement === 'undefined') {
				resolve(window.prompt(cfg.keyboardStageLabel || 'اختر المرحلة المسموحة لنقل الفرصة', stageName(allowed[0])) || '');
				return;
			}
			var dialog = document.createElement('dialog');
			dialog.className = 'adc-crm-board-dialog adc-crm-keyboard-dialog';
			var form = document.createElement('form');
			form.method = 'dialog';
			var label = document.createElement('label');
			label.textContent = cfg.keyboardStageLabel || 'اختر المرحلة المسموحة لنقل الفرصة';
			label.style.cssText = 'display:block;font-weight:600;margin-bottom:8px';
			var select = document.createElement('select');
			select.required = true;
			select.style.cssText = 'display:block;width:100%;font-weight:400';
			allowed.forEach(function (stage) {
				var option = document.createElement('option');
				option.value = stage;
				option.textContent = stageName(stage);
				select.appendChild(option);
			});
			label.appendChild(select);
			form.appendChild(label);
			var menu = document.createElement('menu');
			var cancel = document.createElement('button');
			cancel.type = 'button';
			cancel.className = 'button';
			cancel.textContent = cfg.cancelLabel || 'إلغاء';
			var ok = document.createElement('button');
			ok.type = 'submit';
			ok.className = 'button button-primary';
			ok.textContent = cfg.keyboardContinueLabel || cfg.confirmLabel || 'متابعة';
			menu.appendChild(cancel);
			menu.appendChild(ok);
			form.appendChild(menu);
			dialog.appendChild(form);
			document.body.appendChild(dialog);
			var value = '';
			cancel.addEventListener('click', function () { dialog.close(); });
			form.addEventListener('submit', function () { value = select.value; });
			dialog.addEventListener('close', function () {
				document.body.removeChild(dialog);
				resolve(value);
			});
			dialog.showModal();
			select.focus();
		});
	}

	function askReason(message, required) {
		required = required !== false;
		return new Promise(function (resolve) {
			if (typeof HTMLDialogElement === 'undefined') {
				resolve(window.prompt(required ? message : message + ' (optional)') || '');
				return;
			}
			var dialog = document.createElement('dialog');
			dialog.className = 'adc-crm-board-dialog';
			var form = document.createElement('form');
			form.method = 'dialog';
			var label = document.createElement('label');
			label.textContent = message;
			label.style.fontWeight = '600';
			var area = document.createElement('textarea');
			area.required = required;
			area.maxLength = 500;
			var menu = document.createElement('menu');
			var cancel = document.createElement('button');
			cancel.type = 'button';
			cancel.className = 'button';
			cancel.textContent = cfg.cancelLabel || 'إلغاء';
			var ok = document.createElement('button');
			ok.type = 'submit';
			ok.className = 'button button-primary';
			ok.textContent = cfg.confirmLabel || 'تأكيد';
			menu.appendChild(cancel);
			menu.appendChild(ok);
			label.appendChild(area);
			form.appendChild(label);
			form.appendChild(menu);
			dialog.appendChild(form);
			document.body.appendChild(dialog);
			var value = '';
			cancel.addEventListener('click', function () { dialog.close(); });
			form.addEventListener('submit', function () { value = area.value.trim(); });
			dialog.addEventListener('close', function () {
				document.body.removeChild(dialog);
				resolve(value);
			});
			dialog.showModal();
			area.focus();
		});
	}

	function askClose(won, vehicles, requestedVehicleId) {
		return new Promise(function (resolve) {
			var dialog = document.createElement('dialog');
			dialog.className = 'adc-crm-board-dialog';
			var form = document.createElement('form');
			form.method = 'dialog';
			function field(text, control) {
				var label = document.createElement('label');
				label.textContent = text;
				label.style.cssText = 'display:block;font-weight:600;margin-bottom:8px';
				control.style.cssText = 'display:block;width:100%;font-weight:400';
				label.appendChild(control);
				form.appendChild(label);
				return control;
			}
			var title = document.createElement('p');
			title.textContent = won ? 'تأكيد إغلاق الفرصة كناجحة (لا يمكن التراجع)' : 'إغلاق الفرصة كخاسرة';
			title.style.fontWeight = '700';
			form.appendChild(title);
			var amount = document.createElement('input');
			var category = document.createElement('select');
			var ref = document.createElement('input');
			var payment = document.createElement('select');
			var vehicle = document.createElement('select');
			var recontact = document.createElement('input');
			var competitor = document.createElement('input');
			var comparativePrice = document.createElement('input');
			if (won) {
				(vehicles || []).forEach(function (item) { var option = document.createElement('option'); option.value = item.id; option.textContent = item.stock_number + ' — ' + (item.brand || '') + ' ' + (item.model || '') + ' (' + item.status + ')'; vehicle.appendChild(option); });
				if (requestedVehicleId) { vehicle.value = String(requestedVehicleId); }
				vehicle.required = true;
				if (!vehicle.options.length) {
					var vehicleWarning = document.createElement('p');
					vehicleWarning.className = 'adc-crm-vehicle-warning';
					vehicleWarning.textContent = 'لا توجد مركبة تشغيلية متاحة في فرع الفرصة. أكمل ربط المخزون قبل إتمام البيع.';
					vehicleWarning.style.cssText = 'color:#b32d2e;font-weight:600;margin:8px 0';
					form.appendChild(vehicleWarning);
				}
				field('السيارة المباعة', vehicle);
				amount.type = 'number';
				amount.min = '1';
				amount.step = '0.01';
				amount.required = true;
				field('مبلغ البيع', amount);
				[['cash', 'نقدي'], ['bank', 'تحويل بنكي'], ['card', 'بطاقة'], ['finance', 'تمويل'], ['other', 'أخرى']].forEach(function (item) { var option = document.createElement('option'); option.value = item[0]; option.textContent = item[1]; payment.appendChild(option); });
				field('طريقة الدفع', payment);
				ref.maxLength = 100;
				field('رقم العقد أو الفاتورة (اختياري)', ref);
				if (won) {
					[vehicle, amount, payment, ref].forEach(function (control) { control.required = false; });
					[vehicle, amount, payment, ref].forEach(function (control) { if (control.parentNode) { control.parentNode.style.display = 'none'; } });
					var workflowNotice = document.createElement('p');
					workflowNotice.textContent = 'يُغلق البيع كناجح بعد اعتماد البيع المرتبط بالعرض والحجز. تسجيل الدفعات والتسليم يتم من الأدوار المختصة.';
					workflowNotice.style.cssText = 'color:#50575e;font-weight:600;margin:10px 0';
					form.appendChild(workflowNotice);
				}
			} else {
				var closureOptions = cfg.closureReasonOptions || { other: 'سبب آخر' };
				Object.keys(closureOptions).forEach(function (key) {
					var item = [closureOptions[key], key];
					var option = document.createElement('option');
					option.value = item[1];
					option.textContent = item[0];
					category.appendChild(option);
				});
				recontact.type = 'datetime-local';
				field('موعد إعادة التواصل (اختياري)', recontact);
				competitor.maxLength = 190;
				field('اسم المنافس (اختياري)', competitor);
				comparativePrice.type = 'number';
				comparativePrice.min = '0';
				comparativePrice.step = '0.01';
				field('السعر المقارن'+(cfg.currencyLabel?' ('+cfg.currencyLabel+')':'')+' (اختياري)', comparativePrice);
				field('سبب الخسارة', category);
			}
			var notes = document.createElement('textarea');
			notes.rows = 3;
			notes.maxLength = 400;
			notes.required = !won;
			field(won ? 'ملاحظات (اختياري)' : 'تفاصيل السبب', notes);
			var menu = document.createElement('menu');
			var cancel = document.createElement('button');
			cancel.type = 'button';
			cancel.className = 'button';
			cancel.textContent = 'إلغاء';
			var ok = document.createElement('button');
			ok.type = 'submit';
			ok.className = 'button button-primary';
			ok.textContent = won ? 'تأكيد البيع' : 'تأكيد الخسارة';
			menu.appendChild(cancel);
			menu.appendChild(ok);
			form.appendChild(menu);
			dialog.appendChild(form);
			document.body.appendChild(dialog);
			var value = null;
			cancel.addEventListener('click', function () { dialog.close(); });
			form.addEventListener('submit', function () {
				if (won) { value = { reason: notes.value.trim() }; return; }
				var text = notes.value.trim();
				value = won
					? { reason: (ref.value.trim() ? 'عقد/فاتورة: ' + ref.value.trim() + '. ' : '') + text, sale_amount: Math.round(parseFloat(amount.value || '0') * 100), vehicle_id: vehicle.value, payment_method: payment.value, invoice_reference: ref.value.trim() }
					: { reason: '[' + category.value + '] ' + text, closure_reason_code: category.value, next_action_at: recontact.value, lost_competitor: competitor.value.trim(), lost_comparative_price: Math.round(parseFloat(comparativePrice.value || '0') * 100) };
			});
			dialog.addEventListener('close', function () {
				document.body.removeChild(dialog);
				resolve(value);
			});
			dialog.showModal();
			(won ? notes : category).focus();
		});
	}

	function requestStage(card, targetStage) {
		if (card.dataset.pending === '1') {
			return;
		}
		var allowed = allowedStages(card);
		if (!allowed || allowed.indexOf(targetStage) < 0) {
			announce('هذا الانتقال غير مسموح من المرحلة الحالية.', 'error');
			return;
		}
		if (card.dataset.needsContact === '1' && targetStage === 'contacted') {
			askContact().then(function (data) {
				if (data) {
					sendMove(card, targetStage, '', data);
				}
			});
			return;
		}
		if (targetStage === 'won' || targetStage === 'lost') {
			askClose(targetStage === 'won', JSON.parse(card.dataset.vehicles || '[]'), card.dataset.requestedVehicleId || '').then(function (data) {
				if (data) {
					sendMove(card, targetStage, data.reason, null, data.sale_amount, data.vehicle_id, data.payment_method, data.invoice_reference, data.next_action_at, data.lost_competitor, data.lost_comparative_price, data.closure_reason_code);
				}
			});
			return;
		}
		var isAssign = card.dataset.stage === 'new' && targetStage === 'assigned';
		var needsReason = targetStage === 'lost' || (card.dataset.stage === 'lost' && targetStage === 'new');
		var inputPromise;
		if (isAssign) {
			if (card.dataset.assignStaff) {
				inputPromise = askStaff(JSON.parse(card.dataset.assignStaff));
			} else if (card.querySelector('form input[name="action"][value="adc_claim_lead"]')) {
				inputPromise = askClaim();
			} else {
				announce(cfg.noAssignmentStaffLabel || 'لا يوجد موظف مبيعات نشط متاح لإسناد الفرصة حاليًا.', 'error');
				return;
			}
		} else if (needsReason) {
			inputPromise = askReason(targetStage === 'lost' ? 'أدخل سبب فقدان الفرصة:' : 'أدخل سبب إعادة فتح الفرصة:');
		} else {
			var transitionMessage = (cfg.transitionNoteLabel || 'Confirm the move to "%s" and add a note if needed:').replace('%s', stageName(targetStage));
			inputPromise = askTransition(targetStage, transitionMessage);
		}
		inputPromise.then(function (reason) {
			if (null === reason) { return; }
			var transition = reason && typeof reason === 'object' ? reason : { reason: reason, next_action_at: '' };
			if ((needsReason || (isAssign && card.dataset.assignStaff)) && !transition.reason) {
				announce(isAssign ? 'اختر الموظف لإسناد الفرصة.' : (targetStage === 'lost' ? 'سبب الفقد مطلوب.' : 'سبب إعادة الفتح مطلوب.'), 'error');
				return;
			}
			sendMove(card, targetStage, transition.reason, null, null, null, null, null, transition.next_action_at, null, null, null, transition.transition_code || '');
		});
	}

	function askClaim() {
		return new Promise(function (resolve) {
			if (typeof HTMLDialogElement === 'undefined') {
				resolve(window.confirm(cfg.claimDescription || 'هل تريد استلام هذه الفرصة لنفسك؟') ? { reason: '' } : null);
				return;
			}
			var dialog = document.createElement('dialog');
			dialog.className = 'adc-crm-board-dialog';
			var form = document.createElement('form');
			form.method = 'dialog';
			var title = document.createElement('p');
			title.textContent = cfg.claimTitle || 'استلام الفرصة';
			title.style.fontWeight = '700';
			var description = document.createElement('p');
			description.textContent = cfg.claimDescription || 'سيتم إسناد هذه الفرصة إلى حسابك ونقلها إلى مرحلة «مسندة». هل تريد المتابعة؟';
			form.appendChild(title);
			form.appendChild(description);
			var menu = document.createElement('menu');
			var cancel = document.createElement('button');
			cancel.type = 'button';
			cancel.className = 'button';
			cancel.textContent = cfg.cancelLabel || 'إلغاء';
			var ok = document.createElement('button');
			ok.type = 'submit';
			ok.className = 'button button-primary';
			ok.textContent = cfg.claimTitle || 'استلام الفرصة';
			menu.appendChild(cancel);
			menu.appendChild(ok);
			form.appendChild(menu);
			dialog.appendChild(form);
			document.body.appendChild(dialog);
			var value = null;
			cancel.addEventListener('click', function () { dialog.close(); });
			form.addEventListener('submit', function () { value = { reason: '' }; });
			dialog.addEventListener('close', function () { document.body.removeChild(dialog); resolve(value); });
			dialog.showModal();
			ok.focus();
		});
	}

	function askTransition(stage, message) {
		return new Promise(function (resolve) {
			var definition = cfg.transitionForms && cfg.transitionForms[stage] ? cfg.transitionForms[stage] : null;
			if (typeof HTMLDialogElement === 'undefined') {
				var fallback = window.prompt(definition && definition.title ? definition.title : message, '');
				resolve(fallback === null ? null : { reason: fallback.trim(), transition_code: '', next_action_at: '' });
				return;
			}
			var dialog = document.createElement('dialog');
			dialog.className = 'adc-crm-board-dialog';
			var form = document.createElement('form');
			form.method = 'dialog';
			var title = document.createElement('p');
			title.textContent = definition && definition.title ? definition.title : message;
			title.style.fontWeight = '700';
			form.appendChild(title);
			if (definition && definition.description) {
				var description = document.createElement('p');
				description.textContent = definition.description;
				description.className = 'description';
				form.appendChild(description);
			}
			var choice = null;
			if (definition && definition.options) {
				var choiceLabel = document.createElement('label');
				choiceLabel.textContent = definition.option_label || cfg.transitionChoiceLabel || 'حالة الانتقال';
				choiceLabel.style.cssText = 'display:block;font-weight:600;margin-bottom:8px';
				choice = document.createElement('select');
				choice.required = true;
				choice.style.cssText = 'display:block;width:100%;font-weight:400;margin-top:6px';
				var placeholder = document.createElement('option');
				placeholder.value = '';
				placeholder.textContent = cfg.transitionChoicePlaceholder || 'اختر خيارًا';
				placeholder.disabled = true;
				placeholder.selected = true;
				choice.appendChild(placeholder);
				Object.keys(definition.options).forEach(function (code) {
					var option = document.createElement('option');
					option.value = code;
					option.textContent = definition.options[code];
					choice.appendChild(option);
				});
				choiceLabel.appendChild(choice);
				form.appendChild(choiceLabel);
			}
			var notesLabel = document.createElement('label');
			notesLabel.textContent = definition && definition.notes_label ? definition.notes_label : (cfg.transitionNotesLabel || 'ملاحظات المرحلة (اختياري)');
			notesLabel.style.cssText = 'display:block;font-weight:600;margin:12px 0 8px';
			var notes = document.createElement('textarea');
			notes.rows = 3;
			notes.maxLength = 4000;
			notes.required = false;
			notes.placeholder = 'ملاحظات المرحلة';
			notesLabel.appendChild(notes);
			form.appendChild(notesLabel);
			var followUp = document.createElement('input');
			followUp.type = 'datetime-local';
			followUp.style.display = definition && definition.follow_up ? 'block' : 'none';
			followUp.style.width = '100%';
			var followUpLabel = document.createElement('label');
			followUpLabel.textContent = cfg.followUpLabel || 'موعد المتابعة التالية (اختياري)';
			followUpLabel.style.cssText = 'display:' + (followUp.style.display === 'none' ? 'none' : 'block') + ';font-weight:600;margin:12px 0 8px';
			followUpLabel.appendChild(followUp);
			form.appendChild(followUpLabel);
			var menu = document.createElement('menu');
			var cancel = document.createElement('button'); cancel.type = 'button'; cancel.className = 'button'; cancel.textContent = cfg.cancelLabel || 'إلغاء';
			var ok = document.createElement('button'); ok.type = 'submit'; ok.className = 'button button-primary'; ok.textContent = cfg.transitionConfirmLabel || 'تأكيد الانتقال';
			menu.appendChild(cancel); menu.appendChild(ok); form.appendChild(menu); dialog.appendChild(form); document.body.appendChild(dialog);
			var value = null;
			cancel.addEventListener('click', function () { dialog.close(); });
			form.addEventListener('submit', function (event) {
				if (choice && !choice.value) {
					event.preventDefault();
					choice.focus();
					return;
				}
				var selectedLabel = choice && choice.options[choice.selectedIndex] ? choice.options[choice.selectedIndex].textContent : '';
				value = { reason: selectedLabel ? selectedLabel + (notes.value.trim() ? ': ' + notes.value.trim() : '') : notes.value.trim(), transition_code: choice ? choice.value : '', next_action_at: followUp.value };
			});
			dialog.addEventListener('close', function () { document.body.removeChild(dialog); resolve(value); });
			dialog.showModal();
			(choice || notes).focus();
		});
	}

	function askContact() {
		return new Promise(function (resolve) {
			var dialog = document.createElement('dialog');
			dialog.className = 'adc-crm-board-dialog';
			var form = document.createElement('form');
			form.method = 'dialog';
			function field(text, control) {
				var label = document.createElement('label');
				label.textContent = text;
				label.style.cssText = 'display:block;font-weight:600;margin-bottom:8px';
				control.style.cssText = 'display:block;width:100%;font-weight:400';
				label.appendChild(control);
				form.appendChild(label);
				return control;
			}
			var title = document.createElement('p');
			title.textContent = 'تسجيل أول تواصل فعلي مع العميل';
			title.style.fontWeight = '700';
			form.appendChild(title);
			var type = document.createElement('select');
			[['call', 'اتصال هاتفي'], ['whatsapp', 'WhatsApp'], ['email', 'رسالة'], ['meeting', 'زيارة'], ['other', 'أخرى']].forEach(function (item) {
				var option = document.createElement('option');
				option.value = item[0];
				option.textContent = item[1];
				type.appendChild(option);
			});
			field('نوع التواصل', type);
			var when = document.createElement('input');
			when.type = 'datetime-local';
			when.required = true;
			var now = new Date();
			now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
			when.value = now.toISOString().slice(0, 16);
			when.max = when.value;
			field('تاريخ ووقت التواصل', when);
			var result = document.createElement('input');
			result.required = true;
			result.maxLength = 500;
			field('نتيجة التواصل', result);
			var notes = document.createElement('textarea');
			notes.required = true;
			notes.rows = 3;
			notes.maxLength = 4000;
			field('ملاحظات مختصرة', notes);
			var next = document.createElement('input');
			next.type = 'datetime-local';
			field('موعد المتابعة التالية (اختياري)', next);
			var menu = document.createElement('menu');
			var cancel = document.createElement('button');
			cancel.type = 'button';
			cancel.className = 'button';
			cancel.textContent = 'إلغاء';
			var ok = document.createElement('button');
			ok.type = 'submit';
			ok.className = 'button button-primary';
			ok.textContent = 'حفظ ونقل إلى «تم التواصل»';
			menu.appendChild(cancel);
			menu.appendChild(ok);
			form.appendChild(menu);
			dialog.appendChild(form);
			document.body.appendChild(dialog);
			var value = null;
			cancel.addEventListener('click', function () { dialog.close(); });
			form.addEventListener('submit', function () {
				value = { type: type.value, contacted_at: when.value, result: result.value.trim(), notes: notes.value.trim(), next_action_at: next.value };
			});
			dialog.addEventListener('close', function () {
				document.body.removeChild(dialog);
				resolve(value);
			});
			dialog.showModal();
			result.focus();
		});
	}

	function askStaff(staff) {
		return new Promise(function (resolve) {
			var dialog = document.createElement('dialog');
			dialog.className = 'adc-crm-board-dialog';
			var form = document.createElement('form');
			form.method = 'dialog';
			var label = document.createElement('label');
			label.textContent = 'اختر موظف المبيعات لإسناد الفرصة:';
			label.style.fontWeight = '600';
			var select = document.createElement('select');
			select.required = true;
			select.style.width = '100%';
			staff.forEach(function (member) {
				var option = document.createElement('option');
				option.value = String(member.id);
				option.textContent = member.name;
				select.appendChild(option);
			});
			var menu = document.createElement('menu');
			var cancel = document.createElement('button');
			cancel.type = 'button';
			cancel.className = 'button';
			cancel.textContent = 'إلغاء';
			var ok = document.createElement('button');
			ok.type = 'submit';
			ok.className = 'button button-primary';
			ok.textContent = 'إسناد';
			menu.appendChild(cancel);
			menu.appendChild(ok);
			label.appendChild(select);
			form.appendChild(label);
			form.appendChild(menu);
			dialog.appendChild(form);
			document.body.appendChild(dialog);
			var value = '';
			cancel.addEventListener('click', function () { dialog.close(); });
			form.addEventListener('submit', function () { value = select.value; });
			dialog.addEventListener('close', function () {
				document.body.removeChild(dialog);
				resolve(value);
			});
			dialog.showModal();
			select.focus();
		});
	}

	function sendMove(card, targetStage, reason, contact, saleAmount, vehicleId, paymentMethod, invoiceReference, nextActionAt, lostCompetitor, lostComparativePrice, closureReasonCode, transitionCode) {
		if (card.dataset.pending === '1') {
			return;
		}
		var previousColumn = card.parentNode;
		var wasNew = card.dataset.stage === 'new';
		var destination = document.querySelector('[data-lead-stage="' + targetStage + '"]');
		if (!destination) {
			announce('تعذر العثور على مرحلة الوجهة.', 'error');
			return;
		}
		card.dataset.pending = '1';
		card.setAttribute('aria-busy', 'true');
		announce('جارٍ تحديث المرحلة...');
		destination.appendChild(card);
		updateCounts();

		var payload;
		if (contact) {
			payload = Object.assign({ action: 'adc_first_contact_ajax', nonce: cfg.nonce, lead_id: card.dataset.leadId, revision: card.dataset.revision || '' }, contact);
		} else if (wasNew && targetStage === 'assigned') {
			payload = card.dataset.assignStaff
				? { action: 'adc_assign_lead_ajax', nonce: cfg.nonce, lead_id: card.dataset.leadId, staff_id: reason }
				: { action: 'adc_claim_lead_ajax', nonce: cfg.nonce, lead_id: card.dataset.leadId };
		} else {
			payload = { action: 'adc_move_lead_stage', nonce: cfg.nonce, lead_id: card.dataset.leadId, stage: targetStage, reason: reason, revision: card.dataset.revision || '' };
			if (saleAmount) { payload.sale_amount = saleAmount; }
			if (vehicleId) { payload.vehicle_id = vehicleId; }
			if (paymentMethod) { payload.payment_method = paymentMethod; }
			if (invoiceReference) { payload.invoice_reference = invoiceReference; }
			if (nextActionAt) { payload.next_action_at = nextActionAt; }
			if (lostCompetitor) { payload.lost_competitor = lostCompetitor; }
			if (lostComparativePrice) { payload.lost_comparative_price = lostComparativePrice; }
			if (closureReasonCode) { payload.closure_reason_code = closureReasonCode; }
			if (transitionCode) { payload.transition_code = transitionCode; }
		}

		fetch(cfg.ajaxUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams(payload)
		}).then(function (response) {
			return response.json().then(function (result) {
				if (!response.ok || !result.success) {
					throw new Error(result.data && result.data.message ? result.data.message : 'تعذر تحديث المرحلة.');
				}
				return result.data;
			});
		}).then(function (result) {
			var next = Array.isArray(result.allowed_stages) ? result.allowed_stages : [];
			card.dataset.stage = result.stage;
			card.dataset.needsContact = '0';
			card.dataset.allowed = JSON.stringify(next);
			if (result.revision) { card.dataset.revision = String(result.revision); }
			card.classList.remove('is-fresh');
			card.draggable = result.stage !== 'new' && next.length > 0;
			announce('تم نقل الفرصة إلى «' + stageName(result.stage) + '».', 'success');
			if (wasNew) {
				window.setTimeout(function () { window.location.reload(); }, 600);
			}
		}).catch(function (error) {
			previousColumn.appendChild(card);
			announce(error.message || 'تعذر الاتصال بالخادم.', 'error');
		}).finally(function () {
			delete card.dataset.pending;
			card.removeAttribute('aria-busy');
			updateCounts();
		});
	}

	document.addEventListener('dragstart', function (event) {
		var card = event.target.closest && event.target.closest('[data-lead-card]');
		if (!card || card.dataset.pending === '1') {
			return;
		}
		activeCard = card;
		card.setAttribute('aria-grabbed', 'true');
		event.dataTransfer.effectAllowed = 'move';
		event.dataTransfer.setData('text/plain', card.dataset.leadId);
		card.classList.add('is-dragging');
		markTargets(card);
	});

	document.addEventListener('dragend', function () {
		if (activeCard) {
			activeCard.classList.remove('is-dragging');
			activeCard.setAttribute('aria-grabbed', 'false');
		}
		activeCard = null;
		clearTargets();
	});

	document.addEventListener('dragover', function (event) {
		if (!activeCard) {
			return;
		}
		if (event.target.closest && event.target.closest('.adc-crm-board-track')) {
			updateAutoScroll(event.clientX);
		}
		var column = event.target.closest && event.target.closest('[data-lead-stage]');
		if (!column) {
			return;
		}
		if (column.classList.contains('is-valid-target')) {
			event.preventDefault();
			event.dataTransfer.dropEffect = 'move';
		}
		document.querySelectorAll('[data-lead-stage].is-over').forEach(function (node) {
			if (node !== column) {
				node.classList.remove('is-over');
			}
		});
		column.classList.add('is-over');
	});

	document.addEventListener('dragenter', function (event) {
		if (activeCard && event.target.closest && event.target.closest('.adc-crm-board-track')) {
			updateAutoScroll(event.clientX);
		}
	});

	document.addEventListener('drop', function (event) {
		var column = event.target.closest && event.target.closest('[data-lead-stage]');
		if (!column || !activeCard) {
			return;
		}
		event.preventDefault();
		var card = activeCard;
		var stage = column.dataset.leadStage;
		clearTargets();
		if (card.dataset.stage !== stage) {
			requestStage(card, stage);
		}
	});

	// Touch devices do not fire HTML5 drag events, so emulate them with pointer events.
	document.addEventListener('pointerdown', function (event) {
		if (event.pointerType !== 'touch') {
			return;
		}
		var card = event.target.closest && event.target.closest('[data-lead-card][draggable="true"]');
		if (!card || event.target.closest('a,button,select,input,textarea') || card.dataset.pending === '1') {
			return;
		}
		touch = { card: card, id: event.pointerId, x: event.clientX, y: event.clientY, startX: event.clientX, startY: event.clientY, ghost: null };
	});

	function startTouchDrag() {
		var ghost = touch.card.cloneNode(true);
		ghost.classList.add('is-touch-ghost');
		ghost.removeAttribute('data-lead-card');
		document.body.appendChild(ghost);
		touch.ghost = ghost;
		activeCard = touch.card;
		touch.card.classList.add('is-dragging');
		touch.card.setAttribute('aria-grabbed', 'true');
		markTargets(touch.card);
	}

	function moveGhost(x, y) {
		if (touch && touch.ghost) {
			touch.ghost.style.left = (x - 120) + 'px';
			touch.ghost.style.top = (y - 24) + 'px';
		}
	}

	function columnAt(x, y) {
		var node = document.elementFromPoint(x, y);
		return node && node.closest ? node.closest('[data-lead-stage]') : null;
	}

	document.addEventListener('pointermove', function (event) {
		if (!touch || event.pointerId !== touch.id) {
			return;
		}
		touch.x = event.clientX;
		touch.y = event.clientY;
		if (!touch.ghost) {
			if (Math.abs(touch.x - touch.startX) + Math.abs(touch.y - touch.startY) > 6) {
				startTouchDrag();
			} else {
				return;
			}
		}
		event.preventDefault();
		moveGhost(touch.x, touch.y);
		updateAutoScroll(touch.x);
		var column = columnAt(touch.x, touch.y);
		document.querySelectorAll('[data-lead-stage].is-over').forEach(function (node) {
			if (node !== column) {
				node.classList.remove('is-over');
			}
		});
		if (column) {
			column.classList.add('is-over');
		}
	}, { passive: false });

	function endTouch(event, cancelled) {
		if (!touch || event.pointerId !== touch.id) {
			return;
		}
		var state = touch;
		touch = null;
		if (!state.ghost) {
			return;
		}
		document.body.removeChild(state.ghost);
		state.card.classList.remove('is-dragging');
		state.card.setAttribute('aria-grabbed', 'false');
		var column = cancelled ? null : columnAt(event.clientX, event.clientY);
		activeCard = null;
		clearTargets();
		if (column && column.dataset.leadStage !== state.card.dataset.stage) {
			requestStage(state.card, column.dataset.leadStage);
		}
	}

	document.addEventListener('pointerup', function (event) { endTouch(event, false); });
	document.addEventListener('pointercancel', function (event) { endTouch(event, true); });

	function openDetails(url, title) {
		var dialog = document.createElement('dialog');
		dialog.className = 'adc-crm-details-dialog';
		var bar = document.createElement('div');
		bar.className = 'adc-crm-details-bar';
		var heading = document.createElement('strong');
		heading.textContent = title;
		var close = document.createElement('button');
		close.type = 'button';
		close.className = 'button';
		close.textContent = '✕ إغلاق';
		close.setAttribute('aria-label', 'إغلاق نافذة التفاصيل');
		bar.appendChild(heading);
		bar.appendChild(close);
		var frame = document.createElement('iframe');
		frame.className = 'adc-crm-details-frame';
		frame.title = title;
		var frameUrl = url + (url.indexOf('?') < 0 ? '?' : '&') + 'adc_modal=1';
		var loads = 0;
		frame.addEventListener('load', function () {
			var currentUrl = '';
			try { currentUrl = frame.contentDocument && frame.contentDocument.URL ? frame.contentDocument.URL : ''; } catch (error) {}
			if (!currentUrl || currentUrl === 'about:blank') {
				return;
			}
			loads += 1;
			if (loads > 1) {
				dialog.close();
			}
		});
		dialog.appendChild(bar);
		dialog.appendChild(frame);
		document.body.appendChild(dialog);
		frame.src = frameUrl;
		close.addEventListener('click', function () { dialog.close(); });
		dialog.addEventListener('click', function (event) {
			if (event.target === dialog) {
				dialog.close();
			}
		});
		dialog.addEventListener('close', function () {
			document.body.removeChild(dialog);
			// A second load means a form inside the dialog was submitted.
			if (loads > 1) {
				window.location.reload();
			}
		});
		dialog.showModal();
	}

	var dragMoved = false;
	function suppressClick() {
		dragMoved = true;
		window.setTimeout(function () { dragMoved = false; }, 400);
	}
	document.addEventListener('dragend', suppressClick, true);
	document.addEventListener('pointerup', function () { if (touch && touch.ghost) { suppressClick(); } }, true);

	document.addEventListener('click', function (event) {
		var card = event.target.closest && event.target.closest('[data-lead-card]');
		if (!card || dragMoved || event.target.closest('button,select,input,textarea,form')) {
			return;
		}
		var link = card.querySelector('[data-lead-details]');
		var anchor = event.target.closest('a');
		if (!link || (anchor && anchor !== link)) {
			return;
		}
		event.preventDefault();
		var name = card.querySelector('.adc-crm-card-head strong');
		openDetails(link.href, name ? name.textContent : 'تفاصيل الفرصة');
	});

	document.addEventListener('keydown', function (event) {
		if (!event.target.matches || !event.target.matches('[data-lead-card]')) {
			return;
		}
		if ((event.key === ' ' || event.key === 'Spacebar') && event.target.dataset.pending !== '1') {
			event.preventDefault();
			askKeyboardStage(event.target).then(function (stage) {
				if (stage) {
					requestStage(event.target, stage);
				}
			});
			return;
		}
		if (event.key === 'Enter') {
			var link = event.target.querySelector('[data-lead-details]');
			if (link) {
				openDetails(link.href, link.textContent);
			}
		}
	});

	// The legacy quick-update form remains available for accessibility and no-JS
	// fallback, but its submit is confirmed through the same transition dialog.
	document.querySelectorAll('form').forEach(function (form) {
		var action = form.querySelector('input[name="action"][value="adc_update_lead_stage"]');
		if (!action) { return; }
		form.addEventListener('submit', function (event) {
			if (form.dataset.transitionConfirmed === '1') { return; }
			event.preventDefault();
			var stage = form.querySelector('select[name="stage"]');
			if (!stage) { return; }
			askTransition(stage.value, 'تأكيد نقل الفرصة إلى «' + stage.options[stage.selectedIndex].text + '»').then(function (data) {
				if (!data) { return; }
				var reason = form.querySelector('[name="reason"]');
				if (reason && data.reason) { reason.value = data.reason; }
				if (data.next_action_at) {
					var followUp = document.createElement('input');
					followUp.type = 'hidden'; followUp.name = 'next_action_at'; followUp.value = data.next_action_at; form.appendChild(followUp);
				}
				if (data.transition_code) {
					var transitionCode = document.createElement('input');
					transitionCode.type = 'hidden'; transitionCode.name = 'transition_code'; transitionCode.value = data.transition_code; form.appendChild(transitionCode);
				}
				form.dataset.transitionConfirmed = '1';
				form.submit();
			});
		});
	});

	if (window.self !== window.top) {
		document.documentElement.classList.add('adc-in-modal');
	}

	updateCounts();
})();
