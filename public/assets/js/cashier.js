document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector('[data-cashier-cart-form]');
    const lineContainer = document.querySelector('[data-cart-lines]');
    const subtotalElement = document.querySelector('[data-cart-subtotal]');
    const taxElement = document.querySelector('[data-cart-tax]');
    // Preview only: the server revalidates current prices and the order’s approved tax rate.
    const rate = form?.dataset.taxRate;
    let taxBasisPoints = typeof rate === 'string' && /^(?:\d{1,2}|100)\.\d{2}$/.test(rate)
        ? Number(rate.replace('.', '')) : NaN;
    const taxCents = (subtotal) => Number((BigInt(subtotal) * BigInt(taxBasisPoints) + 5000n) / 10000n);
    const totalElement = document.querySelector('[data-cart-total]');
    const calculatorTotalElement = document.querySelector('[data-calculator-total]');
    const cashReceivedInput = document.querySelector('[data-cash-received]');
    const changeDueElement = document.querySelector('[data-change-due]');
    const cashStatusElement = document.querySelector('[data-cash-status]');
    const saveButton = document.querySelector('[data-save-order]');
    const itemsInput = form?.querySelector('input[name="items_json"]');
    const initialData = document.getElementById('cashier-initial-cart');
    const clearButton = document.querySelector('[data-clear-cart]');
    const searchInput = document.querySelector('[data-product-search]');
    const noResults = document.querySelector('[data-no-results]');
    const stockMessage = document.querySelector('[data-stock-message]');
    const customizeStockMessage = document.querySelector('[data-customize-stock-message]');
    const categoryFilters = document.querySelector('[data-category-filters]');
    const customizeDialog = document.querySelector('[data-customize-dialog]');

    document.addEventListener('submit', (event) => {
        const cancelForm = event.target.closest('form[data-confirm-cancel]');
        if (cancelForm && !window.confirm(cancelForm.dataset.confirmCancel || 'Cancel this order?')) {
            event.preventDefault();
        }
    });

    if (!Number.isInteger(taxBasisPoints) || taxBasisPoints < 0 || taxBasisPoints > 10000) {
        if (saveButton) saveButton.disabled = true;
        return;
    }

    if (!(form instanceof HTMLFormElement) || !(lineContainer instanceof HTMLElement)
        || !(subtotalElement instanceof HTMLElement) || !(totalElement instanceof HTMLElement)
        || !(calculatorTotalElement instanceof HTMLOutputElement)
        || !(cashReceivedInput instanceof HTMLInputElement)
        || !(changeDueElement instanceof HTMLOutputElement)
        || !(cashStatusElement instanceof HTMLElement)
        || !(saveButton instanceof HTMLButtonElement) || !(itemsInput instanceof HTMLInputElement)
        || !(initialData instanceof HTMLElement) || !(clearButton instanceof HTMLButtonElement)
        || !(customizeDialog instanceof HTMLDialogElement)) {
        return;
    }

    const taxPreview = form.dataset.taxUrl ? window.GabolsTaxPreview?.create(form) : null;
    let verifyingTax = false;
    let taxVerifiedSubmit = false;
    const refreshTax = async () => {
        if (!taxPreview) throw new Error('Tax verification unavailable. Reload POS.');
        const data = await taxPreview.refresh();
        taxBasisPoints = Number(data.rate.replace('.', ''));
        renderCart();
        return data;
    };
    const cart = [];
    let editInput = form.querySelector('input[name="pending_edit_json"]');
    const pendingWarning = document.querySelector('[data-pending-cart-warning]');
    let editActions = {removed_item_ids:[], removed_addons:{}};
    let paymentMethod = null;
    const syncPaymentReview = data => {
        // Reuse the authenticated saved review, including stable line IDs for subsequent edits.
        form.querySelector('[name="order_id"]').value = String(data.order_id);
        if (!editInput) {
            editInput = document.createElement('input');
            editInput.type = 'hidden'; editInput.name = 'pending_edit_json'; form.append(editInput);
        }
        editActions = {fingerprint:data.fingerprint, removed_item_ids:[], removed_addons:{}};
        cart.splice(0, cart.length, ...data.items.map(item => ({...item, key:'saved:'+item.saved_item_id})));
        form.dataset.taxUrl = data.tax_url;
        form.dataset.taxSource = 'saved'; form.dataset.taxRate = data.tax_rate;
        taxBasisPoints = Number(data.tax_rate.replace('.', ''));
        saveButton.textContent = 'Save changes';
        renderCart();
    };
    const gcashModal = window.GabolsGCashModal?.create(form, syncPaymentReview, () => renderCart());
    const cashModal = window.GabolsGCashModal?.create(form, syncPaymentReview, () => renderCart(), 'Cash');
    try { if (editInput) editActions = JSON.parse(editInput.value); } catch (_) { /* Server rejects invalid review metadata. */ }
    const invalidPrice = line => line.priceInvalid === true || line.unitPriceCents <= 0;
    const unresolved = line => invalidPrice(line) || line.variantUnavailable === true || line.addons.some(addon => addon.unavailable === true);
    const markRemoved = line => {
        if (!line.saved_item_id) return;
        if (!editActions.removed_item_ids.includes(line.saved_item_id)) editActions.removed_item_ids.push(line.saved_item_id);
        delete editActions.removed_addons[line.saved_item_id];
    };
    let stockEngine = null;
    try {
        stockEngine = globalThis.GabolsCartStock.create(JSON.parse(
            document.getElementById('cashier-stock-data')?.textContent || 'null'
        ));
    } catch (_) { /* Missing stock data fails closed; reload retrieves a fresh snapshot. */ }
    const currentStock = () => stockEngine?.snapshot(cart) || {
        valid: false, remaining: () => 0, configured: () => false,
    };
    let cartStock = currentStock();
    const cards = [...document.querySelectorAll('[data-product-card]')];
    let activeCategory = 'all';
    let customizingCard = null;
    const formatCents = (cents) => `₱${(cents / 100).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    })}`;
    const parseCents = (value) => {
        const match = /^(\d{1,8})(?:\.(\d{1,2}))?$/.exec(String(value));
        if (!match) {
            return 0;
        }
        return Number(match[1]) * 100 + Number((match[2] || '').padEnd(2, '0'));
    };
    const parseCashCents = (value) => {
        const amount = String(value).trim();
        if (!/^(?:\d{1,8}|\d{1,3}(?:,\d{3})+)(?:\.\d{1,2})?$/.test(amount)) {
            return null;
        }
        const [whole, fraction = ''] = amount.replace(/,/g, '').split('.');
        const cents = Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
        return Number.isSafeInteger(cents) ? cents : null;
    };
    const updateCashCalculator = (totalCents) => {
        calculatorTotalElement.textContent = formatCents(totalCents);
        cashReceivedInput.disabled = cart.length === 0;
        cashReceivedInput.setAttribute('aria-invalid', 'false');
        cashStatusElement.classList.remove('is-error', 'is-insufficient');

        if (cart.length === 0) {
            cashReceivedInput.value = '';
            changeDueElement.textContent = '—';
            cashStatusElement.textContent = 'Add items to enable the calculator.';
            return;
        }

        if (cashReceivedInput.value.trim() === '') {
            changeDueElement.textContent = '—';
            cashStatusElement.textContent = 'Enter cash received to calculate change.';
            return;
        }

        const receivedCents = parseCashCents(cashReceivedInput.value);
        if (receivedCents === null) {
            changeDueElement.textContent = '—';
            cashReceivedInput.setAttribute('aria-invalid', 'true');
            cashStatusElement.classList.add('is-error');
            cashStatusElement.textContent = 'Enter a valid amount with up to two decimal places.';
            return;
        }

        if (receivedCents < totalCents) {
            changeDueElement.textContent = '—';
            cashStatusElement.classList.add('is-insufficient');
            cashStatusElement.textContent = `Insufficient Cash. Add ${formatCents(totalCents - receivedCents)} more.`;
            return;
        }

        changeDueElement.textContent = formatCents(receivedCents - totalCents);
        cashStatusElement.textContent = receivedCents === totalCents
            ? 'Exact amount received.'
            : 'Change calculated. This is not a payment.';
    };
    const lineKey = (variantId, addonIds) => `${variantId}:${[...addonIds].sort((a, b) => a - b).join(',')}`;
    const makeCartLine = (button, variant, quantity, addons) => {
        const variantId = Number(variant.dataset.variantId);
        const normalizedAddons = addons.map((addon) => ({
            id: Number(addon.id),
            name: addon.name,
            priceCents: parseCents(addon.price),
        }));
        return {
            key: lineKey(variantId, normalizedAddons.map((addon) => addon.id)),
            variant_id: variantId,
            quantity,
            addon_ids: normalizedAddons.map((addon) => addon.id),
            productName: button.dataset.productName || 'Product',
            variantLabel: variant.dataset.variantLabel || 'Standard',
            unitPriceCents: parseCents(variant.dataset.price || '0'),
            imageUrl: button.dataset.imageUrl || '',
            addons: normalizedAddons,
        };
    };
    const showStockMessage = (message) => {
        [stockMessage, customizeStockMessage].forEach((element) => {
            if (element instanceof HTMLElement) {
                element.textContent = message;
                element.hidden = message === '';
            }
        });
    };
    const addLine = (line, allowExistingQuantity = false) => {
        if (invalidPrice(line) && !allowExistingQuantity) {
            showStockMessage('Price not configured. Selling price must be greater than ₱0.00.');
            return false;
        }
        const remainingServings = cartStock.remaining(line.variant_id, line.addon_ids);
        if (!allowExistingQuantity && line.quantity > remainingServings) {
            showStockMessage(remainingServings > 0
                ? `Only ${remainingServings} more serving${remainingServings === 1 ? '' : 's'} of ${line.productName} ${remainingServings === 1 ? 'is' : 'are'} available.`
                : `No additional servings of ${line.productName} are available.`);
            return false;
        }
        const existing = cart.find((entry) => entry.key === line.key);
        if (!existing && cart.length >= 50) {
            showStockMessage('An order cannot contain more than 50 product lines.');
            return false;
        }
        if (existing) {
            if (existing.quantity + line.quantity > 99) {
                window.alert('A product line cannot exceed 99 servings.');
                return false;
            }
            existing.quantity += line.quantity;
        } else {
            cart.push(line);
        }
        renderCart();
        return true;
    };
    const renderCart = () => {
        cartStock = currentStock();
        lineContainer.replaceChildren();
        let totalCents = 0;
        if (cart.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'pos-empty-cart';
            const icon = document.createElement('span');
            icon.setAttribute('aria-hidden', 'true');
            icon.textContent = '+';
            const title = document.createElement('p');
            title.textContent = 'No items in the current order yet.';
            const hint = document.createElement('small');
            hint.textContent = 'Select a product to start a new order.';
            empty.append(icon, title, hint);
            lineContainer.append(empty);
        }

        cart.forEach((line, index) => {
            const row = document.createElement('article');
            row.className = 'pos-cart-item' + (unresolved(line) ? ' is-unavailable' : '');
            const image = document.createElement(line.imageUrl ? 'img' : 'span');
            image.className = 'pos-cart-thumbnail';
            if (line.imageUrl) {
                image.src = line.imageUrl;
                image.alt = '';
            } else {
                image.setAttribute('aria-hidden', 'true');
                image.textContent = 'G';
            }
            const productInfo = document.createElement('div');
            productInfo.className = 'pos-cart-product';
            const title = document.createElement('strong');
            title.textContent = line.productName;
            const variant = document.createElement('small');
            variant.textContent = line.variantLabel;
            productInfo.append(title, variant);
            for (const addon of line.addons) {
                const addonRow = document.createElement('small');
                addonRow.textContent = '+ ' + addon.name + ' (' + formatCents(addon.priceCents) + ')'
                    + (addon.unavailable ? ' · Unavailable add-on' : '');
                if (line.saved_item_id) {
                    const removeAddon = document.createElement('button');
                    removeAddon.type = 'button';removeAddon.className = 'pos-button pos-button--secondary pos-saved-addon-remove';
                    removeAddon.textContent = 'Remove';removeAddon.setAttribute('aria-label','Remove saved add-on ' + addon.name);
                    removeAddon.addEventListener('click',()=>{
                        const ids = editActions.removed_addons[line.saved_item_id] || [];
                        if (addon.isSaved !== false && !ids.includes(addon.id)) ids.push(addon.id);
                        editActions.removed_addons[line.saved_item_id] = ids;
                        line.addons = line.addons.filter(entry=>entry.id !== addon.id);
                        line.addon_ids = line.addons.map(entry=>entry.id);
                        renderCart();
                    });
                    addonRow.append(removeAddon);
                }
                productInfo.append(addonRow);
            }
            const unitPrice = document.createElement('small');
            unitPrice.className = 'pos-cart-unit-price';
            unitPrice.textContent = 'Unit price ' + formatCents(line.unitPriceCents);
            productInfo.append(unitPrice);
            if (unresolved(line)) {
                const warning = document.createElement('small'); warning.className = 'pending-line-warning';
                warning.textContent = invalidPrice(line) ? 'Price not configured. Remove or replace this selection.'
                    : 'Unavailable — remove or replace this selection before checkout.';
                productInfo.append(warning);
            }

            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'pos-button pos-button--destructive pos-button--icon pos-remove-item';
            remove.textContent = '×';
            remove.setAttribute('aria-label', `Remove ${line.productName}, ${line.variantLabel}`);
            remove.title = `Remove ${line.productName}`;
            remove.addEventListener('click', () => {
                markRemoved(line);
                cart.splice(index, 1);
                renderCart();
            });

            const quantityControls = document.createElement('div');
            quantityControls.className = 'pos-quantity-controls';
            const decrease = document.createElement('button');
            decrease.type = 'button';
            decrease.className = 'pos-button pos-button--secondary pos-button--icon';
            decrease.textContent = '−';
            decrease.setAttribute('aria-label', `Decrease ${line.productName}, ${line.variantLabel}, quantity`);
            decrease.disabled = line.quantity <= 1;
            decrease.addEventListener('click', () => {
                line.quantity--;
                showStockMessage('');
                renderCart();
            });
            const quantity = document.createElement('span');
            quantity.textContent = String(line.quantity);
            const increase = document.createElement('button');
            increase.type = 'button';
            increase.className = 'pos-button pos-button--secondary pos-button--icon';
            increase.textContent = '+';
            increase.setAttribute('aria-label', `Increase ${line.productName}, ${line.variantLabel}, quantity`);
            increase.disabled = line.quantity >= 99
                || cartStock.remaining(line.variant_id, line.addon_ids) < 1;
            increase.addEventListener('click', () => {
                if (cartStock.remaining(line.variant_id, line.addon_ids) < 1) {
                    showStockMessage(`No additional servings of ${line.productName} are available.`);
                } else if (line.quantity < 99) {
                    line.quantity++;
                    showStockMessage('');
                    renderCart();
                }
            });
            quantityControls.append(decrease, quantity, increase);

            const lineTotal = (line.unitPriceCents + line.addons.reduce((sum, addon) => sum + addon.priceCents, 0)) * line.quantity;
            totalCents += lineTotal;
            const amount = document.createElement('strong');
            amount.className = 'pos-cart-line-total';
            amount.textContent = formatCents(lineTotal);
            row.append(image, productInfo, remove, quantityControls, amount);
            lineContainer.append(row);
        });

        subtotalElement.textContent = formatCents(totalCents);
        const tax = taxCents(totalCents);
        if (taxElement instanceof HTMLElement) taxElement.textContent = formatCents(tax);
        totalElement.textContent = formatCents(totalCents + tax);
        updateCashCalculator(totalCents + tax);
        const cashCalculator = form.querySelector('.pos-cash-calculator');
        if (cashCalculator) cashCalculator.hidden = paymentMethod === 'GCash';
        const hasUnresolved = cart.some(unresolved);
        saveButton.disabled = cart.length === 0 || !cartStock.valid || hasUnresolved;
        document.querySelectorAll('[data-select-cash], [data-cash-checkout-submit]').forEach((button) => {
            const enabled = button.matches('[data-cash-checkout-submit]')
                ? (paymentMethod === 'GCash' ? form.dataset.gcashCheckout === 'true'
                    : paymentMethod === 'Cash' ? form.dataset.cashCheckout === 'true'
                        : form.dataset.cashCheckout === 'true' || form.dataset.gcashCheckout === 'true')
                : form.dataset.cashCheckout === 'true';
            button.disabled = !enabled || cart.length === 0 || !cartStock.valid || hasUnresolved;
        });
        document.querySelectorAll('[data-gcash-checkout-submit]').forEach((button) => {
            button.disabled = form.dataset.gcashCheckout !== 'true' || cart.length === 0 || !cartStock.valid || hasUnresolved;
        });
        clearButton.disabled = cart.length === 0;
        showStockMessage(cartStock.valid ? '' : 'Current stock cannot support this cart. Reduce quantities or remove an item; reload the POS if needed.');
        itemsInput.value = JSON.stringify(cart.map((line) => ({
            variant_id: line.variant_id,
            quantity: line.quantity,
            addon_ids: line.addon_ids,
            ...(line.saved_item_id ? {saved_item_id:line.saved_item_id} : {}),
        })));
        if (editInput) editInput.value = JSON.stringify(editActions);
        if (pendingWarning instanceof HTMLElement) {
            pendingWarning.hidden = !hasUnresolved;
            pendingWarning.textContent = cart.some(invalidPrice) ? 'Price not configured. Remove or replace the invalid-priced selection before checkout.'
                : 'Resolve unavailable items/add-ons before checkout. Remove or replace them explicitly.';
        }
        refreshAvailability();
    };

    cashReceivedInput.addEventListener('input', () => {
        const totalCents = cart.reduce((total, line) => total
            + (line.unitPriceCents + line.addons.reduce((sum, addon) => sum + addon.priceCents, 0))
                * line.quantity, 0);
        updateCashCalculator(totalCents + taxCents(totalCents));
    });

    const applyFilters = () => {
        const searchTerm = searchInput instanceof HTMLInputElement
            ? searchInput.value.trim().toLocaleLowerCase()
            : '';
        let visibleCount = 0;
        cards.forEach((card) => {
            const productName = card.querySelector('[data-open-product]')?.dataset.productName || '';
            const matchesSearch = productName.toLocaleLowerCase().includes(searchTerm);
            const matchesCategory = activeCategory === 'all' || card.dataset.category === activeCategory;
            const visible = matchesSearch && matchesCategory;
            card.hidden = !visible;
            if (visible) {
                visibleCount++;
            }
        });
        if (noResults instanceof HTMLElement) {
            noResults.textContent = 'No products found.';
            noResults.hidden = visibleCount > 0;
        }
    };

    const variantOptions = customizeDialog.querySelector('[data-customize-variants]');
    const customizePrice = customizeDialog.querySelector('[data-customize-price]');
    const addonList = customizeDialog.querySelector('[data-customize-addon-list]');
    const addonFieldset = customizeDialog.querySelector('[data-customize-addons]');
    const quantityInput = customizeDialog.querySelector('[data-customize-quantity]');
    const itemTotal = customizeDialog.querySelector('[data-customize-total]');
    const decreaseQuantity = customizeDialog.querySelector('[data-customize-decrease]');
    const increaseQuantity = customizeDialog.querySelector('[data-customize-increase]');
    const variantAvailable = (variant, addonIds = []) => variant instanceof HTMLElement
        && variant.dataset.orderable === 'true' && variant.dataset.recipeConfigured === 'true'
        && variant.dataset.priceConfigured === 'true' && parseCents(variant.dataset.price || '0') > 0
        && cartStock.configured(Number(variant.dataset.variantId), addonIds)
        && cartStock.remaining(Number(variant.dataset.variantId), addonIds) > 0;
    const availabilityLabel = (variant, addonIds = []) => {
        if (!variant || variant.dataset.recipeConfigured !== 'true'
            || !cartStock.configured(Number(variant.dataset.variantId), addonIds)) return 'Recipe not configured';
        if (variant.dataset.priceConfigured !== 'true' || parseCents(variant.dataset.price || '0') <= 0) return 'Price not configured';
        const servings = cartStock.remaining(Number(variant.dataset.variantId), addonIds);
        return servings > 0 ? `${servings} left` : 'Out of stock';
    };
    const variantsFor = card => [...card.querySelectorAll('[data-product-variant]')];
    const selectedCustomizationVariant = () => {
        const selected = variantOptions?.querySelector('input:checked');
        return customizingCard && variantsFor(customizingCard).find(variant => variant.dataset.variantId === selected?.value);
    };
    const updateVariantChoice = (choice, variant) => {
        const input = choice.querySelector('input[type="radio"]');
        if (input) input.disabled = !variantAvailable(variant);
        const status = choice.querySelector('[data-variant-availability]');
        if (status) {
            status.textContent = availabilityLabel(variant);
            status.classList.toggle('is-low-stock', variantAvailable(variant)
                && cartStock.remaining(Number(variant.dataset.variantId)) <= 5);
        }
    };
    const updateCardOptions = card => {
        const variants = variantsFor(card);
        card.querySelectorAll('[data-card-price-variant]').forEach(summary => {
            const variant = variants.find(candidate => candidate.dataset.variantId === summary.dataset.cardPriceVariant);
            summary.dataset.availability = availabilityLabel(variant);
            summary.title = (variant?.dataset.variantLabel || 'Standard') + ' — ' + availabilityLabel(variant);
            summary.classList.toggle('is-unavailable', !variantAvailable(variant));
        });
        const selected = variants.find(variant => variant.dataset.variantId === card.dataset.selectedVariantId);
        const status = card.querySelector('[data-card-availability]');
        const displayVariant = variantAvailable(selected) ? selected : variants.find(variant => variantAvailable(variant)) || selected;
        if (status) status.textContent = availabilityLabel(displayVariant);
        const button = card.querySelector('[data-open-product]');
        if (button) button.disabled = !variants.some(variant => variantAvailable(variant));
    };
    const selectedAddons = () => [...addonList.querySelectorAll('input:checked')].map(input => Number(input.value));
    const updateCustomizationStock = () => {
        const variant = selectedCustomizationVariant();
        if (!variant) return;
        customizingCard.dataset.selectedVariantId = variant.dataset.variantId;
        updateCardOptions(customizingCard);
        const addons = selectedAddons();
        const remaining = cartStock.remaining(Number(variant.dataset.variantId), addons);
        const quantity = Number(quantityInput.value);
        quantityInput.max = String(Math.min(99, remaining));
        customizePrice.textContent = variant.dataset.priceConfigured === 'true'
            ? formatCents(parseCents(variant.dataset.price || '0')) : 'Price not configured';
        const availability = customizeDialog.querySelector('[data-customize-stock-badge]');
        if (availability) availability.textContent = availabilityLabel(variant, addons);
        const valid = variantAvailable(variant, addons)
            && Number.isInteger(quantity) && quantity >= 1 && quantity <= 99 && quantity <= remaining;
        const confirm = customizeDialog.querySelector('[data-confirm-customization]');
        if (confirm) confirm.disabled = !valid;
        if (decreaseQuantity) decreaseQuantity.disabled = !Number.isInteger(quantity) || quantity <= 1;
        if (increaseQuantity) increaseQuantity.disabled = !Number.isInteger(quantity) || quantity >= Math.min(99, remaining);
        // Existing stock engine validates the full selected combination, including shared ingredients.
        addonList.querySelectorAll('input[type="checkbox"]').forEach(input => {
            const combination = [...addons, Number(input.value)];
            input.disabled = !input.checked && (!cartStock.configured(Number(variant.dataset.variantId), combination)
                || cartStock.remaining(Number(variant.dataset.variantId), combination) < Math.max(1, quantity || 1));
        });
        const addonCents = [...addonList.querySelectorAll('input:checked')]
            .reduce((total, input) => total + parseCents(input.dataset.addonPrice || '0'), 0);
        if (itemTotal) itemTotal.textContent = Number.isInteger(quantity) && quantity > 0 && quantity <= 99
            ? formatCents((parseCents(variant.dataset.price || '0') + addonCents) * quantity) : '—';
        if (customizeStockMessage instanceof HTMLElement) {
            customizeStockMessage.hidden = valid;
            customizeStockMessage.textContent = valid ? '' : !variantAvailable(variant, addons)
                ? availabilityLabel(variant, addons) + '. Choose another option or remove an unavailable add-on.'
                : `Choose a quantity from 1 to ${Math.min(99, remaining)}.`;
        }
    };
    const updateCustomizationOptions = () => {
        const variant = selectedCustomizationVariant();
        if (!variant) return;
        const previousAddons = new Set(selectedAddons());
        addonList.replaceChildren();
        [...variant.querySelectorAll('[data-addon-option]')].forEach(option => {
            const label = document.createElement('label');
            label.className = 'pos-addon-choice';
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.value = option.dataset.addonId || '';
            checkbox.dataset.addonName = option.dataset.addonName || '';
            checkbox.dataset.addonPrice = option.dataset.addonPrice || '0';
            checkbox.checked = previousAddons.has(Number(checkbox.value));
            const name = document.createElement('span');
            name.textContent = option.dataset.addonName || 'Add-on';
            const price = document.createElement('small');
            price.textContent = `+${formatCents(parseCents(option.dataset.addonPrice || '0'))}`;
            label.append(checkbox, name, price);
            addonList.append(label);
        });
        addonFieldset.hidden = addonList.children.length === 0;
        updateCustomizationStock();
    };
    const refreshAvailability = () => {
        cards.forEach(updateCardOptions);
        if (customizingCard) {
            variantOptions.querySelectorAll('.pos-variant-choice').forEach(choice => {
                const input = choice.querySelector('input');
                const variant = variantsFor(customizingCard).find(candidate => candidate.dataset.variantId === input.value);
                updateVariantChoice(choice, variant);
            });
            updateCustomizationStock();
        }
    };
    addonList.addEventListener('change', updateCustomizationStock);
    quantityInput.addEventListener('input', updateCustomizationStock);
    decreaseQuantity?.addEventListener('click', () => {
        const quantity = Number(quantityInput.value);
        if (Number.isInteger(quantity) && quantity > 1) quantityInput.value = String(quantity - 1);
        updateCustomizationStock();
    });
    increaseQuantity?.addEventListener('click', () => {
        const quantity = Number(quantityInput.value);
        if (Number.isInteger(quantity) && quantity < Number(quantityInput.max)) quantityInput.value = String(quantity + 1);
        updateCustomizationStock();
    });
    variantOptions?.addEventListener('change', event => {
        if (event.target.matches('[data-customize-variant]')) updateCustomizationOptions();
    });
    document.querySelectorAll('[data-open-product]').forEach(button => {
        button.addEventListener('click', () => {
            if (button.disabled || !(variantOptions instanceof HTMLElement)) return;
            const card = button.closest('[data-product-card]');
            if (!(card instanceof HTMLElement)) return;
            const variants = variantsFor(card);
            const selected = variants.find(variant => variant.dataset.variantId === card.dataset.selectedVariantId && variantAvailable(variant))
                || variants.find(variant => variantAvailable(variant));
            if (!variantAvailable(selected)) return;
            customizingCard = card;
            customizeDialog.querySelector('[data-customize-title]').textContent = button.dataset.productName || 'Product';
            variantOptions.replaceChildren();
            addonList.replaceChildren();
            variants.forEach(variant => {
                const choice = document.createElement('label');
                choice.className = 'pos-variant-choice';
                const input = document.createElement('input');
                input.type = 'radio'; input.name = 'pos-customize-variant';
                input.value = variant.dataset.variantId;
                input.dataset.customizeVariant = '';
                input.checked = variant === selected;
                const name = document.createElement('span');
                name.className = 'pos-variant-name';
                name.textContent = variant.dataset.variantLabel || 'Standard';
                const price = document.createElement('strong');
                price.className = 'pos-variant-price';
                price.textContent = variant.dataset.priceConfigured === 'true'
                    ? formatCents(parseCents(variant.dataset.price || '0')) : 'Price not configured';
                const status = document.createElement('small');
                status.className = 'pos-variant-availability'; status.dataset.variantAvailability = '';
                choice.append(input, name, price, status);
                updateVariantChoice(choice, variant);
                variantOptions.append(choice);
            });
            quantityInput.value = '1';
            showStockMessage('');
            updateCustomizationOptions();
            customizeDialog.showModal();
            variantOptions.querySelector('input:checked')?.focus();
        });
    });
    const confirmCustomization = customizeDialog.querySelector('[data-confirm-customization]');
    if (confirmCustomization instanceof HTMLButtonElement) {
        confirmCustomization.addEventListener('click', () => {
            if (!(customizingCard instanceof HTMLElement) || !(quantityInput instanceof HTMLInputElement)) return;
            const productButton = customizingCard.querySelector('[data-open-product]');
            const selectedVariant = selectedCustomizationVariant();
            if (!(productButton instanceof HTMLButtonElement) || !variantAvailable(selectedVariant)) return;
            const quantity = Number(quantityInput.value);
            if (!Number.isInteger(quantity) || quantity < 1 || quantity > 99) {
                quantityInput.reportValidity();
                return;
            }
            const addons = [...addonList.querySelectorAll('input:checked')].map(input => ({
                id: Number(input.value), name: input.dataset.addonName || 'Add-on', price: input.dataset.addonPrice || '0',
            }));
            const added = addLine(makeCartLine(productButton, selectedVariant, quantity, addons));
            if (!added) return;
            customizeDialog.close();
            customizingCard = null;
        });
    }
    customizeDialog.addEventListener('close', () => {
        // A queued close event from the previous item must not clear a newly opened dialog.
        if (customizeDialog.open) return;
        customizingCard = null;
        refreshAvailability();
    });
    customizeDialog.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && customizeDialog.open) {
            event.preventDefault();
            customizeDialog.close('cancel');
        }
    });

    clearButton.addEventListener('click', () => {
        if (cart.length > 0 && window.confirm('Clear all items from this order?')) {
            cart.forEach(markRemoved);
            cart.splice(0, cart.length);
            renderCart();
        }
    });

    if (searchInput instanceof HTMLInputElement) {
        searchInput.addEventListener('input', applyFilters);
        document.addEventListener('keydown', (event) => {
            if ((event.ctrlKey || event.metaKey) && event.key.toLocaleLowerCase() === 'k') {
                event.preventDefault();
                searchInput.focus();
            }
        });
    }

    if (categoryFilters instanceof HTMLElement) {
        categoryFilters.addEventListener('click', (event) => {
            const target = event.target;
            if (!(target instanceof Element)) {
                return;
            }
            const button = target.closest('[data-category-filter]');
            if (!(button instanceof HTMLButtonElement)) {
                return;
            }
            activeCategory = button.dataset.categoryFilter || 'all';
            categoryFilters.querySelectorAll('[data-category-filter]').forEach((filter) => {
                const selected = filter === button;
                filter.classList.toggle('is-active', selected);
                filter.setAttribute('aria-pressed', String(selected));
            });
            applyFilters();
        });
    }

    const selectPayment = method => {
        paymentMethod = method;
        document.querySelector('[data-select-cash]')?.setAttribute('aria-pressed', String(method === 'Cash'));
        document.querySelector('[data-gcash-checkout-submit]')?.setAttribute('aria-pressed', String(method === 'GCash'));
        document.querySelector('[data-cash-checkout-submit]').title = 'Review saved order for ' + method + ' payment';
        const methodStatus = form.querySelector('[data-payment-method-status]');
        methodStatus.textContent = method + ' selected. Click Checkout to review and confirm payment.';
        methodStatus.classList.remove('is-error');
        renderCart();
    };
    document.querySelector('[data-select-cash]')?.addEventListener('click', () => selectPayment('Cash'));
    document.querySelector('[data-gcash-checkout-submit]')?.addEventListener('click', () => selectPayment('GCash'));
    window.addEventListener('pageshow', () => {
        form.dataset.submitting = 'false';
        saveButton.removeAttribute('aria-busy');
        renderCart();
    });
    form.addEventListener('submit', async (event) => {
        const isCheckout = event.submitter?.matches('[data-cash-checkout-submit]');
        if (isCheckout && !paymentMethod) {
            event.preventDefault();
            const methodStatus = form.querySelector('[data-payment-method-status]');
            methodStatus.textContent = 'Please select Cash or GCash.';
            methodStatus.classList.add('is-error');
            document.querySelector('[data-select-cash]:not(:disabled), [data-gcash-checkout-submit]:not(:disabled)')?.focus();
            return;
        }
        if (form.dataset.taxUrl && !taxVerifiedSubmit) {
            event.preventDefault();
            if (verifyingTax || form.dataset.submitting === 'true') return;
            verifyingTax = true;
            const submitter = event.submitter;
            try {
                await refreshTax();
                if (!submitter || !submitter.disabled) {
                    taxVerifiedSubmit = true;
                    try { form.requestSubmit(submitter || undefined); } finally { taxVerifiedSubmit = false; }
                }
            } catch (_) { taxPreview?.failure(); }
            finally { verifyingTax = false; }
            return;
        }
        if (form.dataset.submitting === 'true') {
            event.preventDefault();
            return;
        }
        if (cart.length === 0 || !currentStock().valid || cart.some(unresolved)) {
            event.preventDefault();
            showStockMessage('Current stock cannot support this cart. Reduce quantities or remove an item.');
            return;
        }
        if (isCheckout) {
            const paymentModal = paymentMethod === 'GCash' ? gcashModal : cashModal;
            if (!paymentModal?.open()) { event.preventDefault(); return; }
        }
        form.dataset.submitting = 'true';
        saveButton.disabled = true;
        saveButton.setAttribute('aria-busy', 'true');
    });

    const initialCart = JSON.parse(initialData.textContent || '[]');
    if (Array.isArray(initialCart)) {
        initialCart.forEach((item) => {
            if (item.saved_facts === true) {
                // Saved lines are independent of active catalog cards. Never omit or merge them.
                cart.push({...item,key:'saved:'+item.saved_item_id});
                return;
            }
            const card = cards.find(candidate => [...candidate.querySelectorAll('[data-product-variant]')]
                .some(variant => Number(variant.dataset.variantId) === Number(item.variant_id)));
            const button = card?.querySelector('[data-open-product]');
            const variant = card && [...card.querySelectorAll('[data-product-variant]')]
                .find(candidate => Number(candidate.dataset.variantId) === Number(item.variant_id));
            const ids = (Array.isArray(item.addon_ids) ? item.addon_ids : []).map(Number);
            if (!(card instanceof HTMLElement) || !(button instanceof HTMLButtonElement) || !(variant instanceof HTMLElement)) {
                cart.push({key:'draft:'+cart.length,variant_id:Number(item.variant_id),quantity:Number(item.quantity),addon_ids:ids,
                    productName:'Unavailable selection #'+item.variant_id,variantLabel:'Reload catalog or replace this selection',
                    unitPriceCents:0,imageUrl:'',addons:ids.map(id=>({id,name:'Unavailable add-on #'+id,priceCents:0,unavailable:true})),variantUnavailable:true});
                return;
            }
            const options = [...variant.querySelectorAll('[data-addon-option]')];
            const addons = ids.map(id=>{const option=options.find(candidate=>Number(candidate.dataset.addonId)===id);
                return option?{id,name:option.dataset.addonName,price:option.dataset.addonPrice}:{id,name:'Unavailable add-on #'+id,price:'0',unavailable:true};});
            const line=makeCartLine(button,variant,Number(item.quantity),addons);
            line.addons.forEach((addon,index)=>{addon.unavailable=addons[index].unavailable===true;});
            addLine(line,true);
        });
    }
    applyFilters();
    renderCart();
    if (form.dataset.taxUrl) {
        refreshTax().catch(() => taxPreview?.failure());
        window.addEventListener('focus', () => {
            if (form.dataset.submitting !== 'true') refreshTax().catch(() => taxPreview?.failure());
        });
    }
});
