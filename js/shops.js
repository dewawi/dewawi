$(document).on('click', '.dw-alert__close', function () {
	$(this).closest('.dw-alert').remove();
});

$(document).ready(function () {
	$('[data-albis-url]').each(function () {
		const $container = $(this);
		$.getJSON($container.attr('data-albis-url')).done(function (response) {
			if (response && response.price === Number($container.attr('data-albis-price')) && typeof response.html === 'string' && response.html) $container.html(response.html).prop('hidden', false);
		});
	});

	const $cartState = $('#shop-cart-state');
	if ($cartState.length) {
		const config = JSON.parse($cartState.attr('data-config'));
		const $items = $('#cart-items');
		let revision = config.revision;
		let busy = false;
		let focusId = null;
		let focusRemove = false;
		const currency = new Intl.NumberFormat(document.documentElement.lang || 'de-DE', { style: 'currency', currency: 'EUR' });

		function feedback(message, error = false) {
			$('#cart-feedback').text(message).prop('hidden', !message).toggleClass('alert-danger', error).toggleClass('alert-info', !error);
		}

		function setBusy(value) {
			busy = value;
			$('#cart-container').attr('aria-busy', String(value));
			$('.add-to-cart, .quantity-input, .remove-item, #clear-cart, #checkout-btn').prop('disabled', value);
		}

		function render(response) {
			if (!response || !response.cart || !Number.isInteger(response.revision)) return false;
			revision = response.revision;
			const links = {};
			$items.find('.cart-item').each(function () { links[$(this).attr('data-id')] = $(this).find('.product-details a').attr('href'); });
			$items.empty();
			$.each(response.cart, function (id, item) {
				const $row = $('<div>', { class: 'cart-item' }).attr('data-id', id);
				const $details = $('<div>', { class: 'product-details' });
				const $title = $('<strong>', { class: 'product-title' }).text(item.title);
				$details.append(links[id] ? $('<a>').attr('href', links[id]).append($title) : $title);
				$details.append($('<div>', { class: 'product-sku text-muted' }).text(item.sku));
				$row.append($details);
				$row.append($('<div>', { class: 'cart-price' }).attr('data-label', config.price).text(currency.format(item.price)));
				const $input = $('<input>', { type: 'number', class: 'form-control quantity-input', min: 0, max: 100000, step: 0.0001 })
					.val(item.quantity).attr('data-id', id).attr('aria-label', config.quantity + ' ' + item.title);
				$row.append($('<div>', { class: 'cart-quantity' }).attr('data-label', config.quantity).append($input, $('<span>', { class: 'cart-uom' }).text(item.uom || '')));
				$row.append($('<div>', { class: 'item-total' }).attr('data-label', config.total).text(currency.format(item.total)));
				const $remove = $('<button>', { type: 'button', class: 'btn btn-danger btn-sm remove-item' }).attr('data-id', id)
					.attr('aria-label', config.remove + ' ' + item.title).text(config.remove);
				$row.append($('<div>', { class: 'cart-actions' }).append($remove));
				$items.append($row);
			});
			const empty = Object.keys(response.cart).length === 0;
			$('#cart-empty').prop('hidden', !empty);
			$('.cart-header, .cart-summary').prop('hidden', empty);
			$('#cart-total').text(currency.format(response.total));
			$('#cart-count').text(new Intl.NumberFormat(document.documentElement.lang || 'de-DE', { maximumFractionDigits: 4 }).format(response.cartItemCount));
			$('#checkout-btn').prop('hidden', empty || !response.checkoutEnabled);
			return true;
		}

		function restoreFocus() {
			if (!focusId) return;
			let $target = $items.find(focusRemove ? '.remove-item' : '.quantity-input').filter(function () { return $(this).attr('data-id') === focusId; });
			if (!$target.length) $target = $items.find('.quantity-input').first();
			if (!$target.length) $target = $('#cart-feedback');
			$target.trigger('focus');
			focusId = null;
		}

		function complete(response) {
			if (!render(response)) return false;
			feedback([response.message].concat(response.notices || []).filter(Boolean).join(' '), !response.success);
			setBusy(false);
			restoreFocus();
			return true;
		}

		function reconcile() {
			// A failed response may still have committed. Read the cart before allowing another write.
			$.ajax({ url: config.countUrl, dataType: 'json', timeout: 20000, cache: false }).done(function (response) {
				if (render(response)) {
					feedback([config.failed].concat(response.notices || []).join(' '), true);
					setBusy(false);
					restoreFocus();
				} else unavailable();
			}).fail(unavailable);
		}

		function unavailable() {
			feedback(config.unknown, true);
			$('#cart-reload').prop('hidden', false).trigger('focus');
		}

		function mutate(action, data, element) {
			if (busy) return;
			focusId = $(element).attr('data-id') || (action === 'clear' ? 'clear' : null);
			focusRemove = $(element).hasClass('remove-item');
			setBusy(true);
			feedback(config.saving);
			$.ajax({ url: config[action + 'Url'], method: 'POST', dataType: 'json', timeout: 20000,
				data: Object.assign({}, data, { csrf_token: config.token, revision: revision })
			}).done(function (response) {
				if (action === 'add' && response && response.success) {
					window.location.assign(config.url);
					return;
				}
				if (!complete(response)) reconcile();
			}).fail(function (xhr) {
				if (!complete(xhr.responseJSON)) reconcile();
			});
		}

		$(document).on('click', '.add-to-cart', function () { mutate('add', { id: $(this).attr('data-id'), quantity: 1 }, this); });
		$items.on('change', '.quantity-input', function () {
			if (busy) return;
			const value = this.value;
			if (!/^[0-9]+(?:\.[0-9]{1,4})?$/.test(value) || !this.checkValidity()) {
				feedback(config.invalid, true);
				$(this).attr('aria-invalid', 'true');
				return;
			}
			$(this).removeAttr('aria-invalid');
			mutate('update', { id: $(this).attr('data-id'), quantity: value }, this);
		});
		$items.on('click', '.remove-item', function () { mutate('remove', { id: $(this).attr('data-id') }, this); });
		$('#clear-cart').on('click', function () { mutate('clear', {}, this); });
		$('#checkout-btn').on('click', function () {
			if (!busy && !$items.find('[aria-invalid="true"]').length && config.checkout) window.location.assign(config.checkout);
		});
		$('#cart-reload').on('click', function () { window.location.reload(); });
		$(window).on('pageshow', function (event) { if (event.originalEvent.persisted) window.location.reload(); });
	}

	$('#edit-btn').on('click', function () {
		const config = $cartState.length ? JSON.parse($cartState.attr('data-config')) : null;
		if (config) window.location.assign(config.url);
	});

	// Add a change event listener to the checkbox
	$(document).on('change', 'form#checkout [name="differentshippingaddress"]', toggleShippingFields);
	toggleShippingFields();

	toggleDependentFields();

	// Gerät in Feld "geraetevorschlag" einfügen
	$(document).on('click', '.select-suggestion', function () {
		const selectedSku = $(this).data('sku');
		const selectedTitle = $(this).data('title');
		const $inputSku = $('[name="sku"]');
		const $inputTitle = $('[name="titel"]');

		if ($inputTitle.length) {
			$inputSku.val(selectedSku).focus();
			$inputTitle.val(selectedTitle).focus();
		} else {
			console.warn('Feld nicht gefunden.');
		}
	});

	function setMegaMenu($item, open) {
		const $toggle = $item.children('[data-mega-toggle]');
		const $panel = $item.children('.dw-mega-menu');
		$item.toggleClass('is-open', open);
		$toggle.attr('aria-expanded', open ? 'true' : 'false');
		$panel.prop('hidden', !open);
	}

	function closeMegaMenus($except) {
		$('.dw-mega-nav-item.is-open').each(function () {
			const $item = $(this);
			if (!$except || !$item.is($except)) setMegaMenu($item, false);
		});
	}

	function setSubmenu($item, open) {
		const $toggle = $item.children('.dw-submenu-toggle');
		const panelId = $toggle.attr('aria-controls');
		const $panel = panelId ? $(document.getElementById(panelId)) : $();
		$item.toggleClass('is-open', open);
		$toggle.attr('aria-expanded', open ? 'true' : 'false');
		$panel.prop('hidden', !open);
	}

	function closeSubmenus($scope) {
		($scope || $(document)).find('.dw-submenu-item.is-open').get().reverse().forEach(function (item) {
			setSubmenu($(item), false);
		});
	}

	$(document).on('click', '[data-mega-toggle]', function (event) {
		event.preventDefault();

		const $item = $(this).closest('.dw-mega-nav-item');
		const open = !$item.hasClass('is-open');

		closeMegaMenus($item);
		setMegaMenu($item, open);
	});

	$(document).on('click', '.dw-submenu-toggle', function (event) {
		event.preventDefault();
		setSubmenu($(this).closest('.dw-submenu-item'), $(this).attr('aria-expanded') !== 'true');
	});

	$(document).on('click', function (event) {
		if (!$(event.target).closest('.dw-mega-nav-item').length) closeMegaMenus();
		if (!$(event.target).closest('.dw-submenu-item').length) closeSubmenus($('.dw-main-nav'));
	});

	$(document).on('keydown', function (event) {
		if (event.key !== 'Escape') return;

		const $submenuItem = $(event.target).closest('.dw-submenu-item.is-open');
		if ($submenuItem.length) {
			event.preventDefault();
			const $toggle = $submenuItem.children('.dw-submenu-toggle');
			setSubmenu($submenuItem, false);
			$toggle.trigger('focus');
			return;
		}

		const $megaItem = $(event.target).closest('.dw-mega-nav-item.is-open');
		if ($megaItem.length) {
			event.preventDefault();
			const $toggle = $megaItem.children('[data-mega-toggle]');
			setMegaMenu($megaItem, false);
			$toggle.trigger('focus');
			return;
		}

		if ($('#navbarNav').hasClass('show')) {
			event.preventDefault();
			$('#navbarNav').data('restore-focus', true);
			bootstrap.Collapse.getOrCreateInstance(document.getElementById('navbarNav'), { toggle: false }).hide();
		}
	});

	$('.dw-main-nav').on('focusout', function () {
		const navigation = this;
		setTimeout(function () {
			if (!navigation.contains(document.activeElement)) {
				closeMegaMenus();
				closeSubmenus($(navigation));
			}
		}, 0);
	});

	$('.dw-main-nav').on('focusout', '.dw-mega-nav-item, .dw-submenu-item', function () {
		const item = this;
		setTimeout(function () {
			if (item.contains(document.activeElement)) return;
			const $item = $(item);
			if ($item.hasClass('dw-mega-nav-item')) setMegaMenu($item, false);
			else setSubmenu($item, false);
		}, 0);
	});

	$('.dw-main-nav').on('mouseenter', '.dw-mega-nav-item, .dw-submenu-item', function () {
		if (!window.matchMedia('(min-width: 1200px) and (hover: hover)').matches) return;
		const $item = $(this);
		if ($item.hasClass('dw-mega-nav-item')) {
			closeMegaMenus($item);
			setMegaMenu($item, true);
		} else {
			setSubmenu($item, true);
		}
	}).on('mouseleave', '.dw-mega-nav-item, .dw-submenu-item', function () {
		if (!window.matchMedia('(min-width: 1200px) and (hover: hover)').matches) return;
		const $item = $(this);
		if ($item.hasClass('dw-mega-nav-item')) setMegaMenu($item, false);
		else setSubmenu($item, false);
	});

	$('#navbarNav').each(function () {
		this.addEventListener('hidden.bs.collapse', function () {
			closeMegaMenus();
			closeSubmenus($(this));
			if ($(this).data('restore-focus')) {
				$(this).removeData('restore-focus');
				$('.navbar-toggler').trigger('focus');
			}
		});
	});

	$(document).on('click', '[data-carousel-toggle]', function () {
		const $button = $(this);
		const $carousel = $(document.getElementById($button.attr('aria-controls')));
		const paused = $button.attr('data-paused') !== 'true';
		const carousel = bootstrap.Carousel.getOrCreateInstance($carousel[0]);
		if (paused) carousel.pause(); else carousel.cycle();
		$button.attr('data-paused', paused ? 'true' : 'false')
			.text($button.data(paused ? 'play-label' : 'pause-label'));
	});

	$('.carousel[data-bs-ride="carousel"]').each(function () {
		if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
		bootstrap.Carousel.getOrCreateInstance(this).pause();
		$(this).find('[data-carousel-toggle]').attr('data-paused', 'true').each(function () {
			$(this).text($(this).data('play-label'));
		});
	});

	$('.carousel').each(function () {
		this.addEventListener('slid.bs.carousel', function () {
			$(this).find('.dw-carousel-indicator').removeAttr('aria-current').filter('.active').attr('aria-current', 'true');
		});
	});

	let consentOpener = null;
	$(document).on('click', '[data-consent-open]', function () {
		consentOpener = this;
		$(this).attr('aria-expanded', 'true');
		$('[data-consent-panel]').prop('hidden', false).trigger('focus');
	});

	function closeConsentPanel() {
		$('[data-consent-panel]').prop('hidden', true);
		$('[data-consent-open]').attr('aria-expanded', 'false');
		if (consentOpener) $(consentOpener).trigger('focus');
	}

	$(document).on('click', '[data-consent-close]', function () {
		closeConsentPanel();
	});

	$(document).on('keydown', '[data-consent-panel]:not([data-consent-initial="true"])', function (event) {
		if (event.key !== 'Escape') return;
		event.preventDefault();
		closeConsentPanel();
	});

	const $initialConsent = $('[data-consent-panel][data-consent-initial="true"]');
	if ($initialConsent.length) setTimeout(function () { $initialConsent.trigger('focus'); }, 0);

	enhancePublicForms(document);
	enhanceCheckout();
});

function enhancePublicForms(context) {
	$(context).find('.alert-danger').attr({ role: 'alert', 'aria-live': 'assertive' });
	$(context).find('.dw-field').each(function () {
		const $field = $(this);
		const $control = $field.find('input:not([type="hidden"]), select, textarea').first();
		const $error = $field.find('.dw-field__error').first();
		if (!$control.length || !$error.length || $error.prop('hidden') || !$error.text().trim()) return;

		const controlId = $control.attr('id');
		if (!controlId) return;
		const errorId = controlId + '-error';
		const describedBy = ($control.attr('aria-describedby') || '').split(/\s+/).filter(Boolean);
		if (!describedBy.includes(errorId)) describedBy.push(errorId);
		$error.attr({ id: errorId, role: 'alert' });
		$control.attr({ 'aria-invalid': 'true', 'aria-describedby': describedBy.join(' ') });
	});

	$(context).find('form#contact, form#checkout:not(.dw-checkout-form)').off('submit.dewawiSubmission').on('submit.dewawiSubmission', function (event) {
		const $form = $(this);
		if ($form.data('submitting')) {
			event.preventDefault();
			return;
		}
		$form.data('submitting', true);
		$form.find('button[type="submit"], input[type="submit"]').prop('disabled', true);
	});
}

const siteConversionMarkers = new Set();

function dispatchSiteConversions(events) {
	if (!Array.isArray(events)) return 0;

	let dispatched = 0;
	events.forEach(function (event) {
		if (!event || typeof event !== 'object') return;
		const marker = String(event.id || '');
		const name = String(event.name || '');
		const analyticsInterface = String(event.interface || '');
		const parameters = event.parameters;
		if (!/^[a-f0-9]{32}$/.test(marker) || siteConversionMarkers.has(marker)) return;
		if (!['contact_submitted', 'technical_inquiry_submitted', 'order_submitted'].includes(name)) return;
		if (!parameters || typeof parameters !== 'object' || Array.isArray(parameters)) return;

		const keys = Object.keys(parameters).sort();
		const expectedKeys = name === 'order_submitted' ? ['currency', 'shop_id', 'value'] : ['shop_id'];
		if (keys.length !== expectedKeys.length || keys.some(function (key, index) { return key !== expectedKeys[index]; })) return;
		if (!Number.isInteger(parameters.shop_id) || parameters.shop_id <= 0) return;
		if (name === 'order_submitted'
			&& (!Number.isFinite(parameters.value) || parameters.value < 0
				|| typeof parameters.currency !== 'string' || !/^[A-Z]{3}$/.test(parameters.currency))) return;

		siteConversionMarkers.add(marker);
		if (analyticsInterface === 'gtag' && typeof window.gtag === 'function') {
			window.gtag('event', name, parameters);
			dispatched++;
		} else if (analyticsInterface === 'dataLayer' && Array.isArray(window.dataLayer)) {
			window.dataLayer.push(Object.assign({ event: name }, parameters));
			dispatched++;
		}
	});

	return dispatched;
}

function dispatchSiteConversionElement(element) {
	if (!element || element.dataset.dispatched === 'true') return 0;
	element.dataset.dispatched = 'true';

	try {
		return dispatchSiteConversions(JSON.parse(element.textContent || '[]'));
	} catch (error) {
		return 0;
	}
}

function toggleDependentFields() {
	$('form').each(function () {
		const $form = $(this);
		if (!$form.data('inquiry-details-handler')) {
			this.addEventListener('invalid', function (event) {
				$(event.target).parents('details').prop('open', true);
			}, true);
			$form.data('inquiry-details-handler', true);
		}
		function isActive($group, visited) {
			if (!$group.length) return true;
			const parent = $group.attr('data-depends-on');
			if (visited.includes(parent)) return false;
			const $triggers = $form.find(':input').filter(function () { return this.name === parent; });
			if (!$triggers.length) return false;
			if (!isActive($triggers.first().closest('.dependent-field'), visited.concat(parent))) return false;
			const $choices = $triggers.filter(':radio, :checkbox');
			const value = $choices.length ? ($choices.filter(':checked').val() || '0') : $triggers.first().val();
			const values = $group.attr('data-depends-values');
			return values ? JSON.parse(values).includes(String(value == null ? '' : value)) : String(value == null ? '' : value) === $group.attr('data-depends-value');
		}
		function update() {
			$form.find('.dependent-field').each(function () {
				const $group = $(this);
				const active = isActive($group, []);
				$group.toggle(active).attr('aria-hidden', String(!active));
				$group.find(':input').each(function () {
					const $input = $(this);
					if ($input.data('dependency-disabled') === undefined) $input.data('dependency-disabled', this.disabled);
					$input.prop('disabled', !active || $input.data('dependency-disabled'));
				});
			});
			$form.find('input[data-min-exclusive]').each(function () {
				const minimum = this.getAttribute('data-min-exclusive');
				this.setCustomValidity(!this.disabled && this.value !== '' && Number(this.value) <= Number(minimum) ? 'Bitte geben Sie einen Wert größer als ' + minimum + ' ein.' : '');
			});
			$form.find('details.inquiry-details').each(function () {
				$(this).toggle($(this).find(':input:enabled').length > 0);
			});
		}
		$form.off('.inquiryDependencies').on('change.inquiryDependencies input.inquiryDependencies', ':input', update);
		update();
		$form.find('.select-catalog-suggestion').each(function () {
			const name = $(this).attr('data-item-field');
			const $input = $form.find(':input').filter(function () { return this.name === name; });
			if ($input.val() === $(this).attr('data-itemid')) selectInquiryCatalogItem(this, false);
		});
		// The server renders the current offer with the still valid choices.
		$form.find('.inquiry-equipment').each(function () {
			inquiryEquipmentInput($(this)).val($(this).attr('data-equipment-value'));
			if ($(this).attr('data-equipment-digest')) updateInquiryEquipment(this);
		});
	});
}

function selectInquiryCatalogItem(button, notify = true) {
	const $button = $(button);
	const $form = $button.closest('form');
	const field = $button.attr('data-item-field');
	const $input = $form.find(':input').filter(function () { return this.name === field; });
	if (!$input.length || $input.prop('disabled')) return false;
	$input.val($button.attr('data-itemid'));
	$form.find('[name="sku"]').val($button.attr('data-sku'));
	$form.find('[name="titel"]').val($button.attr('data-title'));
	$form.find('.select-catalog-suggestion').attr('aria-pressed', 'false');
	$form.find('.inquiry-catalog-item').removeClass('is-selected');
	if ($button.hasClass('select-catalog-suggestion')) $button.attr('aria-pressed', 'true').closest('.inquiry-catalog-item').addClass('is-selected');
	const summary = $button.attr('data-summary') ? ' (' + $button.attr('data-summary') + ')' : '';
	$form.find('.inquiry-catalog-choice').text($button.attr('data-itemid') ? $form.attr('data-inquiry-selected') + ' ' + $button.attr('data-sku') + ' – ' + $button.attr('data-title') + summary : $form.attr('data-inquiry-unselected'));
	// Combined model and equipment step: the chosen model is shown in short form, the results stay available behind "change".
	const $chosen = $form.find('[data-inquiry-chosen]');
	if ($chosen.length) {
		const chosen = !!$button.attr('data-itemid');
		$chosen.find('[data-inquiry-chosen-title]').text(chosen ? $button.attr('data-title') : '');
		$chosen.find('[data-inquiry-chosen-price]').text(chosen && $button.attr('data-price') ? '· ' + $button.attr('data-price') : '');
		$chosen.prop('hidden', !chosen);
		$form.find('[data-inquiry-models]').prop('hidden', chosen);
	}
	if (notify) $input.trigger('change');
	return true;
}

// A model chosen (or cleared) by the visitor; in the combined step its equipment follows below.
function chooseInquiryItem(button) {
	const $form = $(button).closest('form');
	const $slot = $form.find('[data-inquiry-equipment-slot]');
	const value = String($(button).attr('data-itemid') || '');
	// Choosing the shown model again keeps its loaded equipment, or the open request for it (no second request on a double click).
	const same = $slot.length && inquiryNamedInput($form, $(button).attr('data-item-field')).val() === value;
	const loaded = same && $slot.find('.inquiry-equipment').length > 0 && !$form.data('equipment-loading');
	const loading = same && value !== '' && $form.data('equipment-loading') && $slot.data('item') === value;
	if (!selectInquiryCatalogItem(button, !loading) || !$slot.length) return;
	if (loaded) { $slot.find('[data-equipment-heading]').trigger('focus'); return; }
	// The results are hidden now: the focus moves to the chosen model with its loading equipment below.
	const $chosen = $form.find('[data-inquiry-chosen]');
	if ($chosen.is(':visible')) $chosen[0].focus({ preventScroll: true });
	if (!loading) loadInquiryEquipment($form[0]);
}

// Fills "%s" of a translated label of the equipment slot.
function inquirySlotText($slot, name, value) {
	return String($slot.attr('data-label-' + name) || '').replace('%s', value);
}

function inquiryNamedInput($form, name) {
	return $form.find(':input').filter(function () { return this.name === name; });
}

// Loads the equipment of the model chosen in the combined step below the models. The step is neither completed nor stored;
// only the latest request counts, and "next" waits for it. The previous equipment choice is posted along so that options
// offered for the new model stay chosen and dropped ones are named. Resolves when the equipment (or no model) is shown.
let inquiryEquipmentRequest = 0;
function loadInquiryEquipment(form, carry) {
	const $form = $(form);
	const $slot = $form.find('[data-inquiry-equipment-slot]');
	const deferred = $.Deferred();
	if (!$slot.length) return deferred.resolve().promise();
	const $equipment = inquiryNamedInput($form, $slot.attr('data-equipment-field'));
	if (carry !== undefined) $slot.data('carry', carry);
	// Another model: chosen options it also offers stay chosen, numbers of containers are not taken over.
	else if ($equipment.val()) $slot.data('carry', String($equipment.val()).replace(/(o:[a-f0-9]{16})x\d+/g, '$1'));
	const request = ++inquiryEquipmentRequest;
	const step = String($form.attr('data-current-step') || '');
	const $next = $form.find('[name="next"]');
	const $status = $form.find('[data-inquiry-equipment-status]');
	const item = String(inquiryNamedInput($form, $slot.attr('data-item-field')).val() || '');
	$equipment.val('');
	if (!item) {
		$slot.removeData('carry').removeData('item').removeAttr('aria-busy').empty();
		$status.text('');
		$form.removeData('equipment-loading');
		$next.prop('disabled', false);
		return deferred.resolve().promise();
	}
	// Visible right below the chosen model (the results are hidden), announced once in the separate status output.
	const model = $form.find('[data-inquiry-chosen-title]').text();
	const $chosen = $form.find('[data-inquiry-chosen]');
	const $loading = $('<div class="inquiry-equipment-loading">').append('<span class="inquiry-equipment-spinner" aria-hidden="true"></span>', $('<span>').text(inquirySlotText($slot, 'loading', model)));
	$form.data('equipment-loading', true);
	$next.prop('disabled', true);
	$slot.data('item', item).attr('aria-busy', 'true').empty().append($loading);
	$status.text(inquirySlotText($slot, 'loading', model));
	// The pressed model button is hidden now: the focus moves to the chosen model instead of getting lost.
	const active = document.activeElement;
	if ($chosen.is(':visible') && (!active || active === document.body || !$(active).is(':visible'))) $chosen[0].focus({ preventScroll: true });
	const box = $loading[0].getBoundingClientRect();
	if (box.top < 0 || box.bottom > window.innerHeight) ($chosen.is(':visible') ? $chosen[0] : $loading[0]).scrollIntoView({ block: 'start' });
	$equipment.val($slot.data('carry') || '');
	const data = $form.serialize() + '&step=' + encodeURIComponent(step) + '&refresh=equipment' + inquiryResumeParam();
	$equipment.val('');
	function current() { return request === inquiryEquipmentRequest && $.contains(document, $slot[0]); }
	$.ajax({ url: window.location.href, method: 'POST', data: data, dataType: 'json', timeout: 30000 }).done(function (response) {
		if (!current()) return deferred.reject();
		if (!response || response.status !== 'ok' || typeof response.equipmentHtml !== 'string') {
			if (!replaceInquiryForm(response)) failed();
			return deferred.reject();
		}
		$form.removeData('equipment-loading');
		$slot.removeAttr('aria-busy').html(response.equipmentHtml);
		$status.text('');
		const $section = $slot.find('.inquiry-equipment');
		$section.each(function () {
			inquiryEquipmentInput($(this)).val($(this).attr('data-equipment-value'));
			if ($(this).attr('data-equipment-digest')) updateInquiryEquipment(this);
		});
		$slot.data('carry', String($equipment.val() || ''));
		$next.prop('disabled', false);
		const heading = $section.find('[data-equipment-heading]')[0] || $section[0];
		if (heading) {
			heading.focus({ preventScroll: true });
			heading.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
		}
		saveInquiryDraft();
		deferred.resolve();
	}).fail(function (xhr) {
		if (!current()) return deferred.reject();
		const response = (xhr && xhr.responseJSON) || {};
		$form.removeData('equipment-loading');
		if (!handleInquiryState(response, step, false) && !replaceInquiryForm(response)) failed(response.message);
		deferred.reject();
	});
	// The model stays chosen and "next" waits: a retry loads only the equipment again, or another model is chosen.
	function failed(message) {
		$form.removeData('equipment-loading');
		$status.text('');
		const $alert = $('<div class="alert alert-warning inquiry-equipment-error" role="alert" data-equipment-error>').append($('<p class="mb-2">').text(message || inquirySlotText($slot, 'failed', model)));
		const $retry = $('<button type="button" class="btn btn-primary" data-equipment-retry>').text($slot.attr('data-label-retry'));
		$alert.append($('<div class="inquiry-equipment-error-actions">').append($retry, $('<button type="button" class="btn btn-outline-secondary" data-inquiry-change-model>').text($slot.attr('data-label-change'))));
		$slot.removeAttr('aria-busy').empty().append($alert);
		$retry.trigger('focus');
	}
	return deferred.promise();
}

function invalidateInquiryVariant(form) {
	const $form = $(form);
	const $selection = $form.find('.inquiry-variants');
	const name = $selection.attr('data-variant-field');
	$form.find(':input').filter(function () { return this.name === name; }).val('');
	$selection.find('.select-inquiry-variant').attr('aria-pressed', 'false');
	$selection.find('.variant-current-selection, .variant-pricing, .variant-review-reasons').hide();
	$selection.find('.variant-pending').text($form.attr('data-inquiry-changed'));
}

function selectInquiryVariant(button) {
	const $button = $(button);
	const $form = $button.closest('form');
	invalidateInquiryVariant($form);
	const values = JSON.parse($button.attr('data-field-values'));
	Object.keys(values).forEach(function (name) {
		$form.find(':input').filter(function () { return this.name === name; }).val(values[name]).trigger('change');
	});
	const name = $button.closest('.inquiry-variants').attr('data-variant-field');
	$form.find(':input').filter(function () { return this.name === name; }).val($button.attr('data-variantid'));
	$button.attr('aria-pressed', 'true');
}

// Equipment choice of the selected model: writes "<offer digest>:<choices>" to the configured hidden field and shows the
// running net total. The server verifies choice, prices and availability again; nothing here is binding.
function inquiryEquipmentInput($section) {
	const name = $section.attr('data-equipment-field');
	return $section.closest('form').find(':input').filter(function () { return this.name === name; });
}

function inquiryEquipmentList(element, name) {
	return String($(element).attr(name) || '').split(' ').filter(Boolean);
}

// Number of containers of a chosen delivery; 1 while the input is not a whole number in range (the form validation then
// stops the step) or the option has no number.
function inquiryEquipmentQuantity(option) {
	const input = $(option).closest('.inquiry-equipment-option').find('[data-equipment-quantity]')[0];
	if (!input || input.disabled) return 1;
	const value = Number(input.value);
	return Number.isInteger(value) && value >= 1 && value <= Number(input.max) ? value : 1;
}

// Fills a translated label of the equipment section (%s, %1$s …) with the given texts.
function inquiryEquipmentText($section, name, args) {
	let next = 0;
	return String($section.attr('data-label-' + name) || '').replace(/%(?:(\d+)\$)?s/g, function (match, position) { return String(args[position ? Number(position) - 1 : next++] || ''); }).trim();
}

function updateInquiryEquipment(section, digest) {
	const $section = $(section);
	const $options = $section.find('[data-equipment-option]');
	const byKey = {};
	$options.each(function () { byKey[$(this).attr('data-equipment-option')] = this; });
	// Not combinable options: a chosen option (with its package contents) blocks the options it excludes.
	const blocked = {};
	$options.filter(':checked').each(function () {
		const adds = [$(this).attr('data-equipment-option')].concat(inquiryEquipmentList(this, 'data-equipment-includes'));
		if (adds.some(function (key) { return blocked[key]; })) { this.checked = false; return; }
		adds.forEach(function (key) { if (byKey[key]) inquiryEquipmentList(byKey[key], 'data-equipment-excludes').forEach(function (other) { blocked[other] = true; }); });
	});
	// Components of a chosen package are included in it: not selectable on their own and not charged twice.
	const packaged = {};
	$options.filter(':checked').each(function () { inquiryEquipmentList(this, 'data-equipment-includes').forEach(function (key) { packaged[key] = true; }); });
	const present = {};
	$options.each(function () {
		const key = $(this).attr('data-equipment-option');
		const inPackage = !!packaged[key];
		// A factory package stays selectable: choosing it is a deliberate switch that replaces what it does not allow.
		const excluded = !inPackage && !this.checked && !!blocked[key] && !this.hasAttribute('data-equipment-fixed');
		if (inPackage) this.checked = false;
		this.disabled = inPackage || excluded;
		if (this.checked || inPackage) present[key] = true;
		// The number of containers belongs to the chosen delivery only; deselected, it starts again at 1.
		const $quantity = $(this).closest('.inquiry-equipment-option').find('[data-equipment-quantity]');
		if (!this.checked) $quantity.val('1');
		$quantity.prop('disabled', !this.checked).closest('[data-equipment-quantity-row]').prop('hidden', !this.checked);
		$(this).closest('.inquiry-equipment-option').toggleClass('is-package', inPackage).toggleClass('is-excluded', excluded).find('[data-equipment-package-note]').prop('hidden', !inPackage);
		$(this).closest('.inquiry-equipment-option').find('[data-equipment-recommended]').prop('hidden', this.disabled);
	});
	// A chosen factory package keeps its contents: competing options say why they are not selectable and how to switch.
	const title = function (element) { return element ? $(element).attr('data-equipment-title') : ''; };
	const chosenPackage = $options.filter('[data-equipment-fixed]:checked')[0];
	// The individual configuration is a display state only (no option code, never posted or priced): chosen deliberately or by a
	// single factory option without a package, never by accessories alone.
	const $own = $section.find('[data-equipment-individual]');
	const own = $own.length > 0 && !chosenPackage && ($section.data('equipment-individual') === true || $options.filter('[data-equipment-factory]:checked').length > 0);
	$own.prop('checked', own).closest('.inquiry-equipment-package').toggleClass('is-chosen', own);
	$section.find('[data-equipment-itemized-title]').text($section.attr(chosenPackage ? 'data-label-add' : ($own.length ? 'data-label-singles' : 'data-label-individual')));
	$options.not('[data-equipment-fixed]').each(function () {
		const key = $(this).attr('data-equipment-option');
		let text = '';
		if (chosenPackage && !packaged[key] && inquiryEquipmentList(chosenPackage, 'data-equipment-excludes').includes(key)) {
			const sets = inquiryEquipmentList(this, 'data-equipment-sets');
			const content = inquiryEquipmentList(chosenPackage, 'data-equipment-includes').find(function (other) { return byKey[other] && inquiryEquipmentList(byKey[other], 'data-equipment-sets').some(function (set) { return sets.includes(set); }); });
			text = content ? inquiryEquipmentText($section, 'held', [title(chosenPackage), title(byKey[content])]) : inquiryEquipmentText($section, 'held-excluded', [title(chosenPackage)]);
		}
		$(this).closest('.inquiry-equipment-option').find('[data-equipment-held-note]').text(text).prop('hidden', !text);
	});
	// Before a switch: leaving the chosen package is told once for all alternatives; a package names the single options it
	// replaces itself. The same effect is told after the switch.
	const singles = $options.not('[data-equipment-fixed]').filter(':checked').get();
	const titles = function (elements) { return elements.map(title).join(', '); };
	const priced = function (element) { const price = $(element).attr('data-equipment-price-text'); return price ? inquiryEquipmentText($section, 'priced', [title(element), price]) : title(element); };
	const replacedBy = function (element) {
		const out = inquiryEquipmentList(element, 'data-equipment-includes').concat(inquiryEquipmentList(element, 'data-equipment-excludes'));
		return singles.filter(function (single) { return out.includes($(single).attr('data-equipment-option')); });
	};
	const dropped = chosenPackage ? inquiryEquipmentText($section, 'switch-dropped', [priced(chosenPackage)]) : '';
	const after = function (replaced) {
		const kept = singles.filter(function (single) { return !replaced.includes(single); });
		const done = [dropped].concat(replaced.length ? [inquiryEquipmentText($section, 'switch-removed', [titles(replaced)])] : []).filter(Boolean);
		return done.concat(done.length && kept.length ? [inquiryEquipmentText($section, 'switch-kept', [titles(kept)])] : []).join(' ');
	};
	const alternatives = $options.filter('[data-equipment-fixed]').not(':checked').get();
	alternatives.forEach(function (element) {
		const replaced = replacedBy(element), kept = singles.filter(function (single) { return !replaced.includes(single); });
		const parts = replaced.length ? [inquiryEquipmentText($section, 'switch-replaces', [titles(replaced)])] : [];
		if (parts.length && kept.length && !chosenPackage) parts.push(inquiryEquipmentText($section, 'switch-keeps', [titles(kept)]));
		$(element).attr('data-equipment-switch-done', after(replaced));
		$(element).closest('.inquiry-equipment-package').find('[data-equipment-switch-note]').text(parts.join(' ')).prop('hidden', !parts.length);
	});
	$options.filter('[data-equipment-fixed]:checked').attr('data-equipment-switch-done', '').closest('.inquiry-equipment-package').find('[data-equipment-switch-note]').text('').prop('hidden', true);
	$options.filter('[data-equipment-fixed]').each(function () { $(this).closest('.inquiry-equipment-package').toggleClass('is-chosen', this.checked); });
	$own.attr('data-equipment-switch-done', own ? '' : after([]));
	const stay = singles.filter(function (single) { return !alternatives.some(function (element) { return replacedBy(element).includes(single); }); });
	const hint = chosenPackage ? [inquiryEquipmentText($section, 'switch-drops', [priced(chosenPackage)])].concat(stay.length ? [inquiryEquipmentText($section, 'switch-keeps', [titles(stay)])] : []).join(' ') : '';
	$section.find('[data-equipment-switch-hint]').text(hint).prop('hidden', !hint);
	// Requirements: met by a chosen (or packaged) alternative or by a supplier choice of its group; open ones keep the total open.
	const supplier = {};
	$section.find('[data-equipment-group]:checked').each(function () { supplier[$(this).attr('data-equipment-group')] = true; });
	const met = function (tokens) {
		return tokens.split('|').some(function (token) { return (token.charAt(0) === 'o' ? present : supplier)[token.slice(2)] === true; });
	};
	let unmet = false;
	$options.each(function () {
		const missing = !!present[$(this).attr('data-equipment-option')] && inquiryEquipmentList(this, 'data-equipment-requires').some(function (tokens) { return !met(tokens); });
		$(this).closest('.inquiry-equipment-option').toggleClass('is-unmet', missing);
		if (missing) unmet = true;
	});
	$section.find('[data-equipment-required]').each(function () {
		const ok = met($(this).attr('data-equipment-required'));
		$(this).prop('hidden', ok);
		if (!ok) unmet = true;
	});
	$section.find('[data-equipment-replaced-by]').each(function () {
		$(this).prop('hidden', !inquiryEquipmentList(this, 'data-equipment-replaced-by').some(function (key) { return present[key]; }));
	});
	$section.find('[data-equipment-requirements-open]').prop('hidden', !unmet);
	const tokens = $section.find('[data-equipment-option]:checked, [data-equipment-group]:checked').map(function () {
		if ($(this).is('[data-equipment-group]')) return 'g:' + $(this).attr('data-equipment-group');
		const quantity = inquiryEquipmentQuantity(this);
		return 'o:' + $(this).attr('data-equipment-option') + (quantity > 1 ? 'x' + quantity : '');
	}).get();
	inquiryEquipmentInput($section).val((digest || $section.attr('data-equipment-digest')) + ':' + tokens.join(','));
	$section.find('.inquiry-equipment-group').each(function () {
		const count = $(this).find('[data-equipment-option]:checked').length;
		$(this).find('[data-equipment-count]').text(count ? ' · ' + $section.attr('data-label-selected').replace('%s', count).replace('%d', count) : '');
	});
	const format = function (units) {
		return new Intl.NumberFormat($section.attr('data-equipment-locale'), { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(units / 10000) + ' ' + $section.attr('data-equipment-currency');
	};
	// Delivered amount of the chosen containers and, with shown prices, their line total.
	$options.filter(':checked').each(function () {
		const $input = $(this).closest('.inquiry-equipment-option').find('[data-equipment-quantity]');
		if (!$input.length) return;
		const quantity = inquiryEquipmentQuantity(this), pack = Number($input.attr('data-equipment-pack')), price = $(this).attr('data-equipment-price');
		const amount = function (value) { return new Intl.NumberFormat($section.attr('data-equipment-locale'), { maximumFractionDigits: 3 }).format(value) + ' ' + $input.attr('data-equipment-pack-unit'); };
		const parts = [inquiryEquipmentText($section, 'quantity-line', [quantity, amount(pack), amount(pack * quantity)])];
		if ($(this).attr('data-equipment-status') === 'priced' && price !== '') parts.push(inquiryEquipmentText($section, 'quantity-line', [quantity, format(Number(price)), format(Number(price) * quantity)]));
		$input.closest('[data-equipment-quantity-row]').find('[data-equipment-quantity-line]').text(parts.join(' · '));
	});
	const $total = $section.find('[data-equipment-total]');
	if (!$total.length) return;
	const base = $section.attr('data-equipment-base');
	let sum = 0;
	let open = base === '' || unmet || $section.find('[data-equipment-group]:checked').length > 0;
	// Open prices are named instead of being counted as 0; equipment chosen only on request has no sum.
	const unpriced = [];
	$options.filter(':checked').each(function () {
		const price = $(this).attr('data-equipment-price');
		if ($(this).attr('data-equipment-status') === 'priced' && price !== '') sum += Number(price) * inquiryEquipmentQuantity(this); else { open = true; unpriced.push(title(this)); }
	});
	const chosen = $options.filter(':checked').length;
	$section.find('[data-equipment-sum]').text(chosen && unpriced.length === chosen ? $section.attr('data-label-chosen-open') : format(sum));
	const named = unpriced.concat($section.find('[data-equipment-group]:checked').map(function () { return $(this).closest('.inquiry-equipment-group').find('.inquiry-equipment-group-title').text().trim(); }).get());
	$section.find('[data-equipment-open-items]').text(named.length ? inquiryEquipmentText($section, 'open-items', [named.join(', ')]) : '').prop('hidden', !named.length);
	if (base !== '') $total.text(format(Number(base) + sum));
	$section.find('[data-equipment-total-label]').text($section.attr(open ? 'data-label-subtotal' : 'data-label-total'));
	$section.find('[data-equipment-open]').prop('hidden', !open);
}

// Restores a draft choice; returns false when part of it is no longer offered. The digest of the draft is kept, so a
// changed offer is shown again for review by the server instead of being continued silently.
function restoreInquiryEquipment($section, value) {
	const match = /^([a-f0-9]{64}):(.*)$/.exec(String(value || ''));
	if (!match) return false;
	const tokens = match[2] ? match[2].split(',') : [];
	$section.find('[data-equipment-option], [data-equipment-group]').prop('checked', false);
	const inputs = tokens.map(function (token) {
		return $section.find(token.charAt(0) === 'g' ? '[data-equipment-group]' : '[data-equipment-option]').filter(function () {
			return $(this).attr(token.charAt(0) === 'g' ? 'data-equipment-group' : 'data-equipment-option') === token.slice(2, 18);
		});
	});
	inputs.forEach(function ($input, index) {
		$input.prop('checked', true);
		const quantity = /x(\d+)$/.exec(tokens[index]);
		if (quantity) $input.closest('.inquiry-equipment-option').find('[data-equipment-quantity]').prop('disabled', false).val(quantity[1]);
	});
	// Package contents and not combinable options are deselected again; such a draft is not kept as it was.
	updateInquiryEquipment($section, match[1]);
	return inputs.every(function ($input) { return $input.length && $input.prop('checked'); });
}

function toggleShippingFields() {
	const $form = $('form#checkout');
	const different = $form.find('[name="differentshippingaddress"]').is(':checked');
	const $shipping = $form.find('#shipping-container');
	$shipping.prop('hidden', !different).attr('aria-hidden', String(!different));
	$shipping.find(':input').prop('disabled', !different);
	$shipping.find('[data-checkout-required]').prop('hidden', !different);
	$shipping.find('[name="shippingname"], [name="shippingstreet"], [name="shippingpostcode"], [name="shippingcity"], [name="shippingcountry"]').prop('required', different);
}

function enhanceCheckout() {
	const $form = $('form#checkout.dw-checkout-form');
	if (!$form.length) return;
	let busy = false;
	let locked = $();
	let uncertainPayload = null;
	let navigating = false;
	const $payment = $form.find('[name="paymentmethod"]');
	const paymentMethods = JSON.parse($payment.attr('data-payment-methods') || '[]');
	const paymentPlaceholder = $payment.find('option[value=""]').text();
	function paymentOptions() {
		const current = $payment.val(), shipping = $form.find('[name="shippingmethod"]').val();
		const methods = paymentMethods.filter(method => method[shipping + 'allowed']);
		$payment.empty().append($('<option>').val('').text(paymentPlaceholder));
		methods.forEach(method => $payment.append($('<option>').val(method.id).text(method.title)));
		$payment.val(methods.some(method => String(method.id) === current) ? current : (methods.length === 1 ? methods[0].id : ''));
	}
	$form.on('change', '[name="shippingmethod"]', paymentOptions);
	paymentOptions();
	function lock() {
		busy = true;
		locked = $form.find(':input:enabled').not(':hidden');
		locked.prop('disabled', true);
		$form.attr('aria-busy', 'true');
	}
	function unlock() {
		busy = false;
		locked.prop('disabled', false);
		$form.attr('aria-busy', 'false');
	}
	function message(text, error = true) {
		$form.find('#checkout-feedback').text(text).prop('hidden', !text).toggleClass('alert-danger', error).toggleClass('alert-info', !error).trigger('focus');
	}
	function edit() {
		$form.find('#checkout-review').empty().prop('hidden', true);
		$form.find('[data-checkout-fields]').prop('hidden', false);
		$form.find('[name="checkout_stage"]').val('preview');
		$('[data-checkout-summary]').find('.dw-checkout-totals, [data-checkout-shipping-status], [data-checkout-payment]').prop('hidden', true);
		$('[data-checkout-recheck]').prop('hidden', false);
	}
	function redirect(response) {
		if (!response || !response.success || typeof response.redirect !== 'string' || !/^\/(?!\/)/.test(response.redirect)) return false;
		navigating = true;
		window.location.assign(response.redirect);
		return true;
	}
	function csrf(response) {
		if (response && typeof response.csrfToken === 'string') $form.find('[name="csrf_token"]').val(response.csrfToken);
	}
	function recover() {
		$form.find('#checkout-recover').prop('disabled', true).prop('hidden', true);
		$.ajax({ url: $form.attr('action'), method: 'POST', dataType: 'json', timeout: 20000, data: uncertainPayload + '&status_only=1' }).done(function (response) {
			csrf(response);
			if (response && response.stored && redirect(response)) return;
			if (response && response.success && response.stored === false) {
				uncertainPayload = null;
				unlock();
				message($form.attr('data-retry'));
			} else recoveryFailed();
		}).fail(recoveryFailed);
	}
	function recoveryFailed() {
		message($form.attr('data-unknown'));
		$form.find('#checkout-recover').prop('hidden', false).prop('disabled', false).trigger('focus');
	}
	$form.on('click', '[name="checkout_edit"]', function (event) {
		event.preventDefault();
		if (busy) return;
		edit();
		$form.find('[data-checkout-fields] :input:visible').first().trigger('focus');
	});
	$form.on('input change', '[data-checkout-fields] :input', function () {
		if (busy) return;
		edit();
		$(this).removeAttr('aria-invalid aria-describedby').closest('.dw-field').find('.dw-field__error').text('').prop('hidden', true);
	});
	$form.on('click', '#checkout-recover', recover);
	$form.on('submit.checkout', function (event) {
		event.preventDefault();
		if (busy || navigating) return;
		if (!this.checkValidity()) { this.reportValidity(); return; }
		const submitter = event.originalEvent && event.originalEvent.submitter;
		const quote = submitter && submitter.name === 'checkout_quote';
		const final = !quote && $form.find('[name="checkout_stage"]').val() === 'confirm';
		const payload = $form.serialize() + (quote ? '&checkout_quote=1' : '');
		$form.find('[aria-invalid]').removeAttr('aria-invalid aria-describedby');
		$form.find('.dw-field__error').text('').prop('hidden', true);
		lock();
		message($form.attr(final ? 'data-saving' : 'data-previewing'), false);
		function failed(xhr) {
			const response = xhr.responseJSON;
			csrf(response);
			if (final && (!response || response.code === 'SHOPS_CHECKOUT_SAVE_UNCERTAIN')) {
				uncertainPayload = payload;
				recoveryFailed();
				recover();
				return;
			}
			unlock();
			message((response && response.message) || $form.attr('data-failed'));
			if (response && response.code === 'SHOPS_FORM_EXPIRED') $form.find(':submit').prop('disabled', true);
			if (response && ['SHOPS_CART_CHANGED', 'SHOPS_CHECKOUT_REVIEW_CHANGED', 'SHOPS_FORM_INVALID', 'SHOPS_SHIPPING_UNAVAILABLE', 'SHOPS_SHIPPING_QUOTE_REQUIRED'].includes(response.code)) edit();
			if (response && response.errors) {
				Object.keys(response.errors).forEach(function (name) {
					const $input = $form.find(':input').not('[type="hidden"]').filter(function () { return this.name === name; });
					const $error = $input.closest('.dw-field').find('.dw-field__error');
					$error.text(Array.from(new Set(Object.values(response.errors[name]))).join(' ')).prop('hidden', false).attr('role', 'alert');
					if ($error.length) $input.attr('aria-invalid', 'true').attr('aria-describedby', $error.attr('id'));
				});
				$form.find('[aria-invalid="true"]').first().trigger('focus');
			}
		}
		$.ajax({ url: $form.attr('action'), method: 'POST', dataType: 'json', timeout: 20000, data: payload }).done(function (response) {
			csrf(response);
			if (redirect(response)) return;
			if (!final && response && response.success && response.reviewHtml) {
				if (response.summaryHtml) $('[data-checkout-summary]').html(response.summaryHtml);
				$('[data-checkout-recheck]').prop('hidden', true);
				$form.find('#checkout-review').html(response.reviewHtml).prop('hidden', false);
				$form.find('[data-checkout-fields]').prop('hidden', true);
				$form.find('[name="checkout_stage"]').val('confirm');
				unlock();
				message('', false);
				$form.find('#checkout-review-title').trigger('focus');
			} else failed({ responseJSON: response });
		}).fail(failed);
	});
}

// Tab-bound draft of a public multi-step form: the visitor's entries only (no tokens, prices or results), kept in sessionStorage
// for this window and form address and removed after submission or "start again". Restored steps are validated by the server again.
const inquiryDraft = {
	key: function () { return 'dewawi-inquiry:' + window.location.pathname + window.location.search; },
	read: function () {
		try {
			const draft = JSON.parse(window.sessionStorage.getItem(this.key()) || 'null');
			return draft && draft.version === 1 && Date.now() - draft.saved < 86400000 ? draft : null;
		} catch (e) {
			return null;
		}
	},
	write: function (draft) {
		try {
			window.sessionStorage.setItem(this.key(), JSON.stringify(Object.assign(draft, { version: 1, saved: Date.now() })));
		} catch (e) { /* Storage unavailable: the form works without a draft. */ }
	},
	clear: function () {
		try { window.sessionStorage.removeItem(this.key()); } catch (e) { /* Nothing stored. */ }
	}
};
let inquiryResuming = false;
let inquiryDraftTimer = null;

function inquiryFieldLabel(input) {
	const label = (input.id && input.form ? input.form.querySelector('label[for="' + CSS.escape(input.id) + '"]') : null) || input.closest('label');
	return label ? label.textContent.replace(/\s+/g, ' ').trim() : '';
}

function captureInquiryStep(form) {
	const step = { values: {}, checks: {}, choices: {}, fields: inquiryStepFields(form) };
	const choiceFields = $(form).find('[data-item-field], [data-variant-field], [data-equipment-field]').map(function () { return $(this).attr('data-item-field') || $(this).attr('data-variant-field') || $(this).attr('data-equipment-field'); }).get();
	$(form).find(':input[name]').each(function () {
		const type = String(this.type || '').toLowerCase();
		if (this.disabled || ['csrf_token', 'inquiry_token'].includes(this.name) || ['submit', 'button', 'reset', 'image', 'file', 'password'].includes(type)) return;
		if (type === 'hidden') {
			if (choiceFields.includes(this.name) && this.value) step.choices[this.name] = this.value;
		} else if (type === 'checkbox' || type === 'radio') {
			step.checks[this.name + '\u0000' + this.value] = { checked: this.checked, label: inquiryFieldLabel(this) };
		} else step.values[this.name] = $(this).val();
	});
	return step;
}

// Names of a step's fields, which identify the step of a draft (see resumeInquiry()).
function inquiryStepFields(form) {
	return $(form).find(':input[name]').map(function () { return ['csrf_token', 'inquiry_token', 'next', 'back'].includes(this.name) ? null : this.name; }).get()
		.filter(function (name, index, all) { return all.indexOf(name) === index; }).sort();
}

// Entries of all draft steps by field name, for a step whose fields changed since the draft was saved.
function inquiryDraftEntries(draft) {
	const merged = { values: {}, checks: {}, choices: {} };
	draft.order.concat(Object.keys(draft.steps)).forEach(function (key) {
		const step = draft.steps[key];
		if (!step) return;
		['values', 'checks', 'choices'].forEach(function (part) { Object.keys(step[part] || {}).forEach(function (name) { if (!(name in merged[part])) merged[part][name] = step[part][name]; }); });
	});
	return merged;
}

// Resolves with false when an earlier model or equipment choice is no longer offered; it is then left for the visitor to choose again.
function fillInquiryStep(form, step) {
	if (!step) return $.when(true);
	const $form = $(form);
	const choices = $form.find('.select-catalog-suggestion').length > 0;
	$form.find(':input[name]').each(function () {
		const type = String(this.type || '').toLowerCase();
		if (type === 'checkbox' || type === 'radio') {
			const saved = step.checks[this.name + '\u0000' + this.value];
			// A confirmation is only restored for unchanged wording; changed consents are asked again.
			if (saved) this.checked = saved.checked && saved.label === inquiryFieldLabel(this);
		} else if (type !== 'hidden' && Object.prototype.hasOwnProperty.call(step.values, this.name) && !(choices && ['sku', 'titel'].includes(this.name))) {
			$(this).val(step.values[this.name]);
		}
	});
	toggleDependentFields();
	let kept = true;
	// Combined step: the model first, then its equipment is loaded and the earlier options are chosen again.
	const $slot = $form.find('[data-inquiry-equipment-slot]');
	const itemField = $slot.attr('data-item-field'), equipmentField = $slot.attr('data-equipment-field');
	let loaded = $.when();
	if ($slot.length && step.choices[itemField]) {
		const $item = $form.find('.select-catalog-suggestion').filter(function () { return $(this).attr('data-item-field') === itemField && $(this).attr('data-itemid') === step.choices[itemField]; });
		const value = step.choices[equipmentField] || '';
		if (!$item.length) kept = false;
		else {
			selectInquiryCatalogItem($item[0], false);
			loaded = loadInquiryEquipment(form, value).then(function () {
				const $equipment = $slot.find('.inquiry-equipment[data-equipment-digest]');
				if (value && !($equipment.length && restoreInquiryEquipment($equipment, value))) kept = false;
			}, function () { kept = false; return $.when(); });
		}
	}
	// Product and variant choices are only kept while the current server answer still offers them.
	Object.keys(step.choices).forEach(function (name) {
		if ($slot.length && (name === itemField || name === equipmentField)) return;
		const $item = $form.find('.select-catalog-suggestion').filter(function () { return $(this).attr('data-item-field') === name && $(this).attr('data-itemid') === step.choices[name]; });
		const $variant = $form.find('.inquiry-variants .select-inquiry-variant:not(:disabled)').filter(function () { return $(this).closest('.inquiry-variants').attr('data-variant-field') === name && $(this).attr('data-variantid') === step.choices[name]; });
		const $equipment = $form.find('.inquiry-equipment').filter(function () { return $(this).attr('data-equipment-field') === name && $(this).attr('data-equipment-digest'); });
		if ($equipment.length) { if (!restoreInquiryEquipment($equipment, step.choices[name])) kept = false; }
		else if ($item.length) selectInquiryCatalogItem($item[0], false);
		else if ($variant.length) selectInquiryVariant($variant[0]);
		else kept = false;
	});
	return loaded.then(function () { return kept; });
}

function saveInquiryDraft() {
	const $form = $('#inquiry-form');
	const step = String($form.attr('data-current-step') || '');
	if (inquiryResuming || !step) return;
	const draft = inquiryDraft.read() || { steps: {}, order: [] };
	draft.steps[step] = captureInquiryStep($form[0]);
	draft.current = step;
	draft.token = String($form.find('[name="inquiry_token"]').val() || '');
	inquiryDraft.write(draft);
}

// A posted step was accepted: later steps follow it in the restore order.
function recordInquiryStep(step) {
	const draft = inquiryDraft.read();
	if (!draft) return;
	const index = draft.order.indexOf(step);
	draft.order = (index < 0 ? draft.order : draft.order.slice(0, index)).concat([step]);
	inquiryDraft.write(draft);
}

// Token of an earlier attempt of a restored draft: the server answers "already sent" if an inquiry was stored under it.
function inquiryResumeParam() {
	const draft = inquiryDraft.read();
	return draft && draft.resume ? '&resume_token=' + encodeURIComponent(draft.resume) : '';
}

// A failed request shows its reason in the form instead of a browser dialog.
function showInquiryNotice(text, failed) {
	const $form = $('#inquiry-form');
	if (!$form.length || !text) return;
	$form.find('[data-inquiry-notice]').remove();
	$('<div class="alert ' + (failed ? 'alert-danger' : 'alert-info') + '" role="' + (failed ? 'alert' : 'status') + '" tabindex="-1" data-inquiry-notice>').text(text).prependTo($form).trigger('focus');
}

function replaceInquiryForm(response) {
	const newContainer = response && response.formHtml ? $(response.formHtml).find('#form-container') : $();
	if (!newContainer.length) return false;
	$('#form-container').replaceWith(newContainer);
	toggleDependentFields();
	enhancePublicForms(newContainer);
	if (!newContainer.find('#inquiry-form').length) inquiryDraft.clear();
	const $invalid = newContainer.find('.is-invalid').first();
	const $notice = newContainer.find('.alert[role="alert"]').first();
	if ($invalid.length) $invalid.trigger('focus');
	else ($notice.length ? $notice : newContainer).attr('tabindex', '-1').trigger('focus');
	return true;
}

// Expired or already stored drafts. Returns true when the response was handled.
function handleInquiryState(response, step, proceed) {
	if (response.status === 'submitted') {
		inquiryDraft.clear();
		showInquiryNotice(response.message);
		$('#inquiry-form').data('closed', true).find('button, input[type="submit"]').prop('disabled', true);
		return true;
	}
	if (response.status !== 'expired') return false;
	resumeInquiry(step, proceed && !response.final, $('#inquiry-form').attr('data-inquiry-expired'), true);
	return true;
}

// Opens a fresh server draft and replays the visitor's accepted steps through the regular step requests. Restoring never
// submits the inquiry; with proceed, a non-final step the visitor had just confirmed is continued.
function resumeInquiry(target, proceed, notice, reload) {
	const draft = inquiryDraft.read();
	if (!draft || inquiryResuming) return;
	inquiryResuming = true;
	draft.resume = draft.token || draft.resume || '';
	inquiryDraft.write(draft);
	let remaining = draft.order.length + 1;
	function stop(message) {
		inquiryResuming = false;
		saveInquiryDraft();
		showInquiryNotice(message);
	}
	function failed(xhr) {
		const response = (xhr && xhr.responseJSON) || {};
		inquiryResuming = false;
		if (response.status === 'submitted') return handleInquiryState(response, target, false);
		if (!replaceInquiryForm(response)) showInquiryNotice(response.message || $('#inquiry-form').attr('data-inquiry-failed'), true);
	}
	function next() {
		const form = $('#inquiry-form')[0];
		if (!form) return stop('');
		const step = String($(form).attr('data-current-step') || '');
		// A step is replayed only while the draft step held all of its fields (fields shown for a choice may still be missing);
		// a step with other fields, e.g. after the form was rearranged, is filled by field name and left for the visitor.
		const saved = draft.steps[step];
		const same = !!saved && Array.isArray(saved.fields) && inquiryStepFields(form).every(function (name) { return saved.fields.includes(name); });
		fillInquiryStep(form, same ? saved : inquiryDraftEntries(draft)).then(function (kept) {
			if (!same || step === target || draft.order.indexOf(step) < 0 || --remaining < 0) {
				inquiryResuming = false;
				saveInquiryDraft();
				if (!kept) return showInquiryNotice($(form).attr('data-inquiry-choice-changed'));
				if (same && proceed && step === target && form.checkValidity()) return submitStep(form, step);
				return showInquiryNotice(notice);
			}
			if (!form.checkValidity()) {
				stop(notice);
				return form.reportValidity();
			}
			const data = $(form).serialize() + '&step=' + encodeURIComponent(step) + inquiryResumeParam();
			$.post(window.location.href, data, null, 'json').done(function (response) {
				if (!replaceInquiryForm(response) || response.status !== 'ok') return stop(notice);
				recordInquiryStep(step);
				next();
			}).fail(failed);
		});
	}
	if (!reload) return next();
	$.get(window.location.href).done(function (html) {
		const $container = $('<div>').append($.parseHTML(String(html))).find('#form-container');
		if (!$container.length) return failed();
		$container.find('[data-inquiry-resume]').remove();
		$('#form-container').replaceWith($container);
		toggleDependentFields();
		enhancePublicForms($container);
		next();
	}).fail(failed);
}

function submitStep(formElement, currentStep, preview = false) {
	if (inquiryResuming) return false;
	if (!formElement.checkValidity()) {
		formElement.reportValidity();
		return false;
	}

	const $form = $(formElement);
	if ($form.data('submitting') || $form.data('equipment-loading') || $form.find('[data-equipment-error]').length) return false;
	$form.data('submitting', true);
	saveInquiryDraft();
	const $buttons = $form.find('button, input[type="submit"]');
	$buttons.prop('disabled', true);
	const formData = $(formElement).serialize() + '&step=' + encodeURIComponent(currentStep) + (preview ? '&preview=1' : '') + inquiryResumeParam();

	$.post(window.location.href, formData, function (response) {
		dispatchSiteConversions(response && response.conversionEvents);
		if (response && response.status === 'ok' && !preview) recordInquiryStep(currentStep);
		if (!replaceInquiryForm(response) && (!response || response.status !== 'ok')) {
			showInquiryNotice((response && response.message) || $form.attr('data-inquiry-failed'), true);
		}
	}, 'json').fail(function (xhr) {
		const response = xhr.responseJSON || {};
		if (handleInquiryState(response, currentStep, !preview)) return;
		// A refused step may return the current form, e.g. updated recommendations; its notice explains the change.
		if (!replaceInquiryForm(response)) showInquiryNotice(response.message || $form.attr('data-inquiry-failed'), true);
	}).always(function () {
		$form.data('submitting', false);
		if (!$form.data('closed')) $buttons.prop('disabled', false);
	});

	return false;
}

// Inline explanation of a selection value: the button shows or hides the text below it.
$(document).on('click', '.inquiry-bergcold-info', function () {
	const $text = $('#' + $(this).attr('aria-controls'));
	const open = $text.prop('hidden');
	$text.prop('hidden', !open);
	$(this).attr('aria-expanded', String(open));
});

$(document).on('input change', '#inquiry-form :input', function () {
	clearTimeout(inquiryDraftTimer);
	inquiryDraftTimer = setTimeout(saveInquiryDraft, 250);
});

$(document).on('click', '[data-inquiry-resume-continue]', function () {
	const draft = inquiryDraft.read();
	$('[data-inquiry-resume]').remove();
	if (draft) resumeInquiry(draft.current || '', false, '', false);
});

$(document).on('click', '[data-inquiry-resume-restart]', function () {
	inquiryDraft.clear();
	$('[data-inquiry-resume]').remove();
	$('#inquiry-form :input:visible').first().trigger('focus');
});

$(function () {
	const $offer = $('[data-inquiry-resume]');
	const draft = $offer.length ? inquiryDraft.read() : null;
	const entered = draft && Object.keys(draft.steps).some(function (step) {
		return Object.values(draft.steps[step].values).some(function (value) { return Array.isArray(value) ? value.length : String(value || '').trim() !== ''; });
	});
	if (entered) $offer.prop('hidden', false);
});

$(document).on('submit', '#inquiry-form', function (event) {
	event.preventDefault();
	submitStep(this, String($(this).data('current-step') || ''));
});

$(document).on('click', '#inquiry-form [data-inquiry-back]', function () {
	goBackStep(String($(this).closest('form').attr('data-current-step') || ''));
});

$(document).on('click', '#inquiry-form .select-catalog-suggestion', function () {
	chooseInquiryItem(this);
});

$(document).on('click', '#inquiry-form .clear-catalog-suggestion', function () {
	chooseInquiryItem(this);
});

$(document).on('click', '#inquiry-form [data-inquiry-change-model]', function () {
	const $form = $(this).closest('form');
	$form.find('[data-inquiry-chosen]').prop('hidden', true);
	$form.find('[data-inquiry-models]').prop('hidden', false);
	$form.find('[data-inquiry-models-title]').trigger('focus');
});

$(document).on('click', '#inquiry-form [data-equipment-retry]', function () {
	loadInquiryEquipment($(this).closest('form')[0]);
});

// Deliberate switch between factory packages and the individual configuration: the previous package with its contents
// is removed (its contents never become chosen single options), options the new package does not allow are replaced,
// compatible options stay; the effect shown before the switch is confirmed in the live status. The individual
// configuration opens the single options at once; returning to a package needs a package choice.
function switchInquiryEquipment($section, choice) {
	const previous = $section.find('[data-equipment-fixed]:checked').not(choice)[0];
	const effect = String($(choice).attr('data-equipment-switch-done') || '');
	const individual = !choice.hasAttribute('data-equipment-fixed');
	$section.find('[data-equipment-fixed]').not(choice).prop('checked', false);
	$section.data('equipment-individual', individual);
	if (!individual) {
		const out = inquiryEquipmentList(choice, 'data-equipment-includes').concat(inquiryEquipmentList(choice, 'data-equipment-excludes'));
		$section.find('[data-equipment-option]').not('[data-equipment-fixed]').each(function () { if (out.includes($(this).attr('data-equipment-option'))) this.checked = false; });
	}
	updateInquiryEquipment($section);
	if (individual) $section.find('[data-equipment-itemized]').prop('open', true);
	const text = individual ? inquiryEquipmentText($section, 'switched-individual', [effect]) : inquiryEquipmentText($section, 'switched', [$(choice).attr('data-equipment-title'), effect]);
	$section.find('[data-equipment-switched]').text(previous || effect ? text : '').prop('hidden', !(previous || effect));
}

$(document).on('input change', '#inquiry-form [data-equipment-quantity]', function () {
	updateInquiryEquipment($(this).closest('.inquiry-equipment'));
});

$(document).on('change', '#inquiry-form .inquiry-equipment-check', function () {
	const $section = $(this).closest('.inquiry-equipment');
	if (this.type === 'radio') { if (this.checked) switchInquiryEquipment($section, this); return; }
	// Explicitly configured alternatives: choosing one deselects the others of the same set.
	const sets = String($(this).attr('data-equipment-sets') || '').split(' ').filter(Boolean);
	if (this.checked && sets.length) {
		const self = this;
		$section.find('[data-equipment-option]').each(function () {
			if (this !== self && String($(this).attr('data-equipment-sets') || '').split(' ').some(function (set) { return sets.includes(set); })) this.checked = false;
		});
	}
	updateInquiryEquipment($section);
});

$(document).on('change input', '#inquiry-form [data-variant-choice]', function () {
	invalidateInquiryVariant($(this).closest('form'));
});

$(document).on('click', '#inquiry-form .select-inquiry-variant', function () {
	selectInquiryVariant(this);
});

$(document).on('click', '#inquiry-form .preview-inquiry-variant', function () {
	const form = $(this).closest('form')[0];
	submitStep(form, String($(form).attr('data-current-step') || ''), true);
});

$(document).on('click', '[data-show-tab]', function () {
	const itemId = String($(this).data('item-id') || '');
	const tabName = String($(this).data('show-tab') || '');
	if (!/^\d+$/.test(itemId) || !/^[a-z0-9_-]+$/i.test(tabName)) return;
	const details = document.getElementById('details_' + itemId);
	if (details) bootstrap.Collapse.getOrCreateInstance(details, { toggle: false }).show();
	const tab = document.querySelector('#productTab_' + itemId + ' a[href="#' + tabName + '_' + itemId + '"]');
	if (tab) bootstrap.Tab.getOrCreateInstance(tab).show();
});

$(document).on('click', '[data-show-section]', function () {
	const sectionName = String($(this).data('show-section') || '');
	if (!/^[a-z0-9_-]+$/i.test(sectionName)) return;
	const section = document.getElementById(sectionName);
	if (!section) return;
	const leasingMessage = $(this).attr('data-albis-message');
	if (leasingMessage) {
		const $message = $(section).find('textarea[name="message"]');
		const current = String($message.val() || '');
		if (!current.includes(leasingMessage)) $message.val(current ? current + '\n\n' + leasingMessage : leasingMessage).trigger('change');
	}
	const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
	section.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'start' });
	section.style.transition = 'background-color 0.5s ease';
	section.style.backgroundColor = '#f8f9fa';
	setTimeout(function () {
		section.style.backgroundColor = '';
	}, 2000);
});

$(document).on('change', '[data-albis-term]', function () {
	const term = String($(this).val());
	const $leasing = $(this).closest('.dw-leasing');
	$leasing.find('[data-albis-details]').each(function () { this.hidden = $(this).attr('data-albis-details') !== term; });
	$leasing.find('[data-albis-interest]').each(function () { this.hidden = $(this).attr('data-albis-interest') !== term; });
});

function goBackStep(currentStep) {
	var $form = $('#inquiry-form');
	if ($form.data('submitting') || inquiryResuming) return false;
	$form.data('submitting', true);
	saveInquiryDraft();
	var $buttons = $form.find('button, input[type="submit"]');
	$buttons.prop('disabled', true);
	var url = $form.attr('action') || window.location.href;
	// Equipment still loading: the previous choice is kept with the step instead of an empty one.
	const $slot = $form.find('[data-inquiry-equipment-slot]');
	if ($form.data('equipment-loading')) { inquiryEquipmentRequest++; inquiryNamedInput($form, $slot.attr('data-equipment-field')).val($slot.data('carry') || ''); }

	// include existing form fields + back flag + current step
	var formData = $form.serialize() +
				'&step=' + encodeURIComponent(currentStep) +
				'&back=1';

	$.post(url, formData, function (response) {
		const newContainer = response && response.formHtml ? $(response.formHtml).find('#form-container') : $();
		if (response && response.status === 'ok' && newContainer.length) {
			$('#form-container').replaceWith(newContainer);
			toggleDependentFields();
			enhancePublicForms(newContainer);
			newContainer.attr('tabindex', '-1').trigger('focus');
		}
	}, 'json').fail(function (xhr) {
		const response = xhr.responseJSON || {};
		if (!handleInquiryState(response, currentStep, false)) showInquiryNotice(response.message || $form.attr('data-inquiry-failed'), true);
	}).always(function () {
		$form.data('submitting', false);
		$buttons.prop('disabled', false);
	});

	return false;
}

