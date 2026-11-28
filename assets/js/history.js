// History page: the signed-in user's real orders, loaded from api/history.php,
// plus a live delivery tracker for orders that are on their way.

// Where the FOOD is. Cancelled is not a stage — it is the tracker being
// abandoned, so it gets its own notice instead of a dot.
const ORDER_STAGES = [
  { key: 'pending', label: 'Placed' },
  { key: 'confirmed', label: 'Confirmed' },
  { key: 'preparing', label: 'Preparing' },
  { key: 'out_for_delivery', label: 'On the Way' },
  { key: 'delivered', label: 'Delivered' },
];

const STATUS_LABELS = {
  pending: 'Pending',
  confirmed: 'Confirmed',
  preparing: 'Preparing',
  out_for_delivery: 'Out for Delivery',
  delivered: 'Delivered',
  cancelled: 'Cancelled',
};

// Orders still in motion. These get a map; finished ones do not.
const ACTIVE_STATUSES = ['pending', 'confirmed', 'preparing', 'out_for_delivery'];

const TRACK_INTERVAL_MS = 10000;

const ICONS = {
  receipt: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/></svg>',
  check: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"/></svg>',
  phone: '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 01-2.18 2 19.79 19.79 0 01-8.63-3.07 19.5 19.5 0 01-6-6 19.79 19.79 0 01-3.07-8.67A2 2 0 014.11 2h3a2 2 0 012 1.72c.13.96.36 1.9.7 2.81a2 2 0 01-.45 2.11L8.09 9.91a16 16 0 006 6l1.27-1.27a2 2 0 012.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0122 16.92z"/></svg>',
  card: '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="1" y="4" width="22" height="16" rx="2"/><line x1="1" y1="10" x2="23" y2="10"/></svg>',
  warning: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>',
};

// orderId -> { map, courierMarker, route, status, timer }
const trackers = new Map();

// Where the MONEY is. Deliberately separate from the delivery status above:
// a GCash order is paid before it is cooked, a COD order is delivered before
// it is paid, so one label could not describe both.
function paymentLabel(order) {
  if (order.paymentMethod === 'gcash') {
    return {
      pending: 'Awaiting GCash payment',
      paid: 'Paid via GCash',
      failed: 'GCash payment failed',
      refunded: 'Refunded',
      unpaid: 'Unpaid',
    }[order.paymentStatus] || 'GCash';
  }
  return order.paymentStatus === 'paid' ? 'Paid on delivery' : 'Cash on Delivery';
}

// MySQL hands back "YYYY-MM-DD HH:MM:SS". Safari refuses to parse that with a
// space in it, so swap in the "T" the Date constructor expects.
function formatOrderDate(value) {
  const date = new Date(String(value || '').replace(' ', 'T'));
  if (isNaN(date.getTime())) return '';
  return date.toLocaleString(undefined, {
    month: 'short', day: 'numeric', year: 'numeric',
    hour: 'numeric', minute: '2-digit',
  });
}

function progressTracker(status) {
  if (status === 'cancelled') {
    return `<div class="order-cancelled-notice">${ICONS.warning}<span>This order was cancelled</span></div>`;
  }

  const current = ORDER_STAGES.findIndex(stage => stage.key === status);
  if (current === -1) return '';
  const finished = status === 'delivered';

  return `<div class="order-progress">${ORDER_STAGES.map((stage, i) => {
    const state = i < current || (finished && i === current) ? 'completed' : (i === current ? 'active' : '');
    const step = `
      <div class="progress-step ${state}">
        <div class="progress-dot">${ICONS.check}</div>
        <span class="progress-label">${stage.label}</span>
      </div>`;
    const line = i < ORDER_STAGES.length - 1
      ? `<div class="progress-line ${i < current ? 'completed' : ''}"></div>`
      : '';
    return step + line;
  }).join('')}</div>`;
}

function isTrackable(order) {
  return order.lat !== null && order.lng !== null && ACTIVE_STATUSES.includes(order.status);
}

function orderCard(order) {
  const items = order.items.map(item => `
    <div class="order-item">
      <span class="order-item-name">
        <span class="item-qty-badge">${item.quantity}x</span> ${escapeHtml(item.name)}
      </span>
      <span class="order-item-price">${formatPrice(item.price * item.quantity)}</span>
    </div>`).join('');

  const map = isTrackable(order)
    ? `<div class="order-track">
         <div class="order-track-head">
           <span class="order-track-title">Live tracking</span>
           <span class="order-track-eta" id="eta-${order.id}"></span>
         </div>
         <div class="order-map" id="order-map-${order.id}"></div>
       </div>`
    : '';

  return `
    <div class="order-card">
      <div class="order-header">
        <div class="order-header-left">
          <div class="order-id-wrapper">
            ${ICONS.receipt}
            <p class="order-id">Order #${order.id}</p>
          </div>
          <span class="order-date">${escapeHtml(formatOrderDate(order.createdAt))}</span>
        </div>
        <span class="order-status order-status-${escapeHtml(order.status)}">
          ${escapeHtml(STATUS_LABELS[order.status] || order.status)}
        </span>
      </div>

      ${progressTracker(order.status)}
      ${map}

      <div class="order-items">${items}</div>

      <div class="order-footer">
        <div class="order-delivery">
          <p>Delivery Address</p>
          <p class="order-delivery-address">${escapeHtml(order.address)}</p>
          <p class="order-phone">${ICONS.phone}${escapeHtml(order.phone)}</p>
        </div>
        <div class="order-total">
          <p>Total</p>
          <span class="order-total-amount">${formatPrice(order.total)}</span>
          <p class="order-payment-method">${ICONS.card}${escapeHtml(paymentLabel(order))}</p>
        </div>
      </div>
    </div>`;
}

// ── Live tracking ──

function destroyTrackers() {
  trackers.forEach(tracker => {
    clearInterval(tracker.timer);
    tracker.map.remove();
  });
  trackers.clear();
}

async function initTracker(order) {
  const container = document.getElementById(`order-map-${order.id}`);
  if (!container || trackers.has(order.id)) return;

  const data = await api(`track_order.php?orderId=${order.id}`);
  if (!data.success || !data.trackable) {
    container.closest('.order-track').remove();
    return;
  }

  const map = baseMap(`order-map-${order.id}`, [data.destination.lat, data.destination.lng], 14);
  L.marker([data.store.lat, data.store.lng], { icon: ICON_STORE() })
    .addTo(map).bindPopup(data.store.name);
  L.marker([data.destination.lat, data.destination.lng], { icon: ICON_HOME() })
    .addTo(map).bindPopup('Your delivery address');

  // The route is fetched once and reused; only the courier moves.
  const route = await fetchRoute(data.store, data.destination);
  L.polyline(route, { color: '#ff6b35', weight: 4, opacity: 0.65 }).addTo(map);
  map.fitBounds(L.polyline(route).getBounds(), { padding: [30, 30] });

  const courierMarker = L.marker(
    pointAlongRoute(route, data.courier ? data.courier.progress : 0),
    { icon: ICON_COURIER() }
  ).addTo(map).bindPopup('Your courier');

  const tracker = { map, courierMarker, route, status: order.status, timer: null };
  trackers.set(order.id, tracker);

  applyTrack(order.id, data);
  tracker.timer = setInterval(() => pollTrack(order.id), TRACK_INTERVAL_MS);
}

function applyTrack(orderId, data) {
  const tracker = trackers.get(orderId);
  if (!tracker) return;

  const progress = data.courier ? data.courier.progress : 0;
  tracker.courierMarker.setLatLng(pointAlongRoute(tracker.route, progress));

  const eta = document.getElementById(`eta-${orderId}`);
  if (!eta) return;
  if (data.order.status === 'out_for_delivery') {
    eta.textContent = data.etaMinutes > 0 ? `Arriving in about ${data.etaMinutes} min` : 'Arriving any moment';
  } else {
    eta.textContent = 'Still in the kitchen';
  }
}

async function pollTrack(orderId) {
  const tracker = trackers.get(orderId);
  if (!tracker || document.hidden) return;

  const data = await api(`track_order.php?orderId=${orderId}`);
  if (!data.success || !data.trackable) return;

  // The admin panel moved this order along, so the card itself is now out of
  // date — re-render everything rather than patching one marker.
  if (data.order.status !== tracker.status) {
    loadHistory();
    return;
  }
  applyTrack(orderId, data);
}

// ── Page ──

function show(id, visible) {
  const el = document.getElementById(id);
  if (el) el.hidden = !visible;
}

async function loadHistory() {
  const data = await api('history.php');

  show('history-loading', false);
  destroyTrackers();

  if (!data.success) {
    // 401 is not an error to apologise for — it just means "log in first".
    const needsLogin = /log in/i.test(data.error || '');
    show('history-auth', needsLogin);
    if (!needsLogin) {
      document.getElementById('history-error').textContent =
        data.error || 'Could not load your orders. Please try again.';
    }
    return;
  }

  show('history-auth', false);
  document.getElementById('history-error').textContent = '';

  const orders = data.orders || [];
  show('history-empty', orders.length === 0);
  show('history-orders', orders.length > 0);
  document.getElementById('history-orders').innerHTML = orders.map(orderCard).join('');

  orders.filter(isTrackable).forEach(initTracker);
}

document.addEventListener('DOMContentLoaded', loadHistory);

// Coming back from the GCash tab does not reload the page, so refresh when it
// regains focus — that is when a "pending" payment has usually become "paid".
document.addEventListener('visibilitychange', () => {
  if (document.visibilityState === 'visible') loadHistory();
});
