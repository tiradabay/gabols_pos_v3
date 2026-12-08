/* Cart-local reservations only. The server still validates and deducts inventory at payment. */
(function (root, factory) {
    const api = factory();
    if (typeof module === 'object' && module.exports) module.exports = api;
    else root.GabolsCartStock = api;
})(globalThis, () => {
    'use strict';
    const MAX = 999999999999n;
    const quantity = value => {
        const match = /^(\d{1,9})(?:\.(\d{1,3}))?$/.exec(String(value));
        if (!match) throw new Error('Invalid ingredient quantity.');
        return BigInt(match[1]) * 1000n + BigInt((match[2] || '').padEnd(3, '0'));
    };
    const identifier = value => Number.isSafeInteger(Number(value)) && Number(value) > 0
        ? String(Number(value)) : null;
    const create = data => {
        const ingredients = new Map(), variants = new Map(), addons = new Map();
        if (!data || !Array.isArray(data.variants) || !Array.isArray(data.addons)) {
            throw new Error('Stock snapshot is unavailable. Reload the POS.');
        }
        const recipe = components => {
            const usage = new Map();
            let valid = Array.isArray(components);
            for (const component of Array.isArray(components) ? components : []) {
                const id = identifier(component.ingredient_id);
                try {
                    const stock = quantity(component.available_quantity);
                    const required = quantity(component.required_per_serving);
                    const active = component.active === true;
                    const previous = ingredients.get(id);
                    // A concurrently changed snapshot must never advertise the larger stock value.
                    ingredients.set(id, { stock: previous && previous.stock < stock ? previous.stock : stock,
                        active: active && (!previous || previous.active) });
                    if (!id || required < 1n || component.valid === false || !active || usage.has(id)) valid = false;
                    usage.set(id, required);
                } catch (_) { valid = false; }
            }
            return { usage, valid };
        };
        for (const addon of data.addons) {
            const id = identifier(addon.id);
            if (!id || addons.has(id)) throw new Error('Invalid add-on snapshot.');
            addons.set(id, recipe(addon.requirements));
        }
        for (const variant of data.variants) {
            const id = identifier(variant.id);
            if (!id || variants.has(id)) throw new Error('Invalid variant snapshot.');
            const base = recipe(variant.requirements);
            variants.set(id, { ...base, valid: base.valid && variant.configured === true && base.usage.size > 0,
                addonIds: new Set((variant.addon_ids || []).map(identifier)) });
        }
        const requirements = (variantId, addonIds = []) => {
            const variant = variants.get(identifier(variantId));
            if (!variant?.valid || !Array.isArray(addonIds) || addonIds.length > 25) return null;
            const usage = new Map(variant.usage), selected = new Set();
            for (const addonId of addonIds) {
                const id = identifier(addonId), addon = addons.get(id);
                if (!id || selected.has(id) || !variant.addonIds.has(id) || !addon?.valid) return null;
                selected.add(id);
                for (const [ingredient, amount] of addon.usage) {
                    const combined = (usage.get(ingredient) || 0n) + amount;
                    if (combined > MAX) return null;
                    usage.set(ingredient, combined);
                }
            }
            return usage;
        };
        const snapshot = cart => {
            const reserved = new Map();
            let valid = Array.isArray(cart) && cart.length <= 50;
            for (const line of Array.isArray(cart) ? cart : []) {
                const usage = requirements(line.variant_id, line.addon_ids);
                if (!usage || !Number.isInteger(line.quantity) || line.quantity < 1 || line.quantity > 99) {
                    valid = false; continue;
                }
                for (const [id, amount] of usage) {
                    const combined = (reserved.get(id) || 0n) + amount * BigInt(line.quantity);
                    reserved.set(id, combined);
                    if (combined > MAX) valid = false;
                }
            }
            for (const [id, amount] of reserved) {
                const ingredient = ingredients.get(id);
                if (!ingredient?.active || ingredient.stock < amount) valid = false;
            }
            return {
                valid,
                configured: (variantId, addonIds = []) => requirements(variantId, addonIds) !== null,
                remaining: (variantId, addonIds = []) => {
                    const usage = requirements(variantId, addonIds);
                    if (!valid || !usage) return 0;
                    let servings = MAX;
                    for (const [id, amount] of usage) {
                        const ingredient = ingredients.get(id);
                        if (!ingredient?.active || amount < 1n) return 0;
                        const remaining = ingredient.stock - (reserved.get(id) || 0n);
                        const possible = remaining > 0n ? remaining / amount : 0n;
                        if (possible < servings) servings = possible;
                    }
                    return Number(servings);
                },
            };
        };
        return { snapshot };
    };
    return { create };
});
