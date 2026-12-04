const compareItems = ([idA, qtyA], [idB, qtyB]) => {
    if (String(idA) !== String(idB)) {
        return String(idA) < String(idB) ? -1 : 1;
    }
    return Number(qtyA) - Number(qtyB);
};

const selectedRates = (shippingRates) => (shippingRates || []).map(
    (shippingPackage) => ((shippingPackage && shippingPackage.shipping_rates) || [])
        .filter((rate) => rate.selected)
        .map((rate) => rate.rate_id)
);

export const buildAvailabilityKey = ({ shippingAddress, billingAddress, cart } = {}) => {
    const totals = (cart && cart.cartTotals) || {};
    const items = ((cart && cart.cartItems) || [])
        .map((item) => [item.id, item.quantity])
        .sort(compareItems);

    return JSON.stringify([
        (shippingAddress && shippingAddress.country) || '',
        (billingAddress && billingAddress.country) || '',
        totals.total_price,
        totals.currency_code,
        items,
        selectedRates(cart && cart.shippingRates),
    ]);
};

export const createAvailabilityChecker = ({ request, onRequestStart = () => {}, onSettled = () => {} }) => {
    const answers = new Map();
    const inFlight = new Map();
    let latestKey = null;
    let waiting = [];

    const settleLatest = (key, content) => {
        if (key !== latestKey) {
            return;
        }
        onSettled(key, content);
        const available = '' !== content;
        const callers = waiting;
        waiting = [];
        callers.forEach((resolve) => resolve(available));
    };

    const startRequest = (key, payload) => {
        onRequestStart(key);
        const pending = new Promise((resolve) => resolve(request(key, payload)))
            .then((content) => {
                answers.set(key, content);
                return content;
            })
            .catch(() => '')
            .then((content) => {
                inFlight.delete(key);
                settleLatest(key, content);
            });
        inFlight.set(key, pending);
    };

    return (key, payload) => new Promise((resolve) => {
        latestKey = key;
        waiting.push(resolve);

        if (answers.has(key)) {
            settleLatest(key, answers.get(key));
            return;
        }
        if (!inFlight.has(key)) {
            startRequest(key, payload);
        }
    });
};
