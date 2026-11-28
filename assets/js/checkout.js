// Checkout page: order summary built from the cart, delivery form, and placing the order.

const TRASH_ICON = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 01-2 2H8a2 2 0 01-2-2L5 6"/></svg>';
const FORM_FIELDS = ['street', 'city', 'state', 'zip', 'building', 'floor', 'apt', 'landmark', 'notes', 'phone'];
const DRAFT_KEY = 'craveh-checkout-draft';

let currentUser = null;

// Delivery pin. Null is allowed — the order still goes through, it just
// cannot be tracked on a map afterwards.
let deliveryPin = null;
let checkoutMap = null;
let pinMarker = null;

function field(name) {
  return document.getElementById('co-' + name);
}

function selectedPaymentMethod() {
  const checked = document.querySelector('input[name="payment-method"]:checked');
  return checked ? checked.value : 'cod';
}

function renderCart() {
  const container = document.getElementById('checkout-items');
  const total = getCartTotal();
  const empty = cart.length === 0;

  document.getElementById('checkout-summary-footer').hidden = empty;
  document.getElementById('checkout-details').hidden = empty;
  document.getElementById('checkout-total').textContent = formatPrice(total);
  updatePlaceOrderLabel();

  if (empty) {
    container.innerHTML = `
      <div class="empty-state">
        <h3>Your cart is empty</h3>
        <p>Add some items from the menu before checking out.</p>
        <a href="menu.html" class="btn btn-primary">Browse Menu</a>
      </div>`;
    return;
  }

  container.innerHTML = cart.map(item => `
    <div class="checkout-item" data-id="${escapeHtml(item.id)}">
      <div class="checkout-item-info">
        <img class="checkout-item-image" src="${escapeHtml(imageUrl(item.image))}" alt="${escapeHtml(item.name)}">
        <div class="checkout-item-details">
          <span class="checkout-item-name">${escapeHtml(item.name)}</span>
          <span class="checkout-item-price">${formatPrice(item.price)} each</span>
        </div>
      </div>
      <div class="checkout-item-controls">
        <div class="quantity-controls">
          <button type="button" class="quantity-btn" data-action="decrease" aria-label="Decrease quantity"${item.quantity <= 1 ? ' disabled' : ''}>−</button>
          <span class="quantity-display">${item.quantity}</span>
          <button type="button" class="quantity-btn" data-action="increase" aria-label="Increase quantity"${item.quantity >= MAX_QUANTITY ? ' disabled' : ''}>+</button>
        </div>
        <button type="button" class="btn-remove" data-action="remove" aria-label="Remove ${escapeHtml(item.name)}">${TRASH_ICON}</button>
      </div>
    </div>`).join('');
}

// ── Delivery form ──

function readForm() {
  const values = {};
  FORM_FIELDS.forEach(name => (values[name] = field(name).value.trim()));
  values.phone = values.phone.replace(/[\s-]/g, '');
  return values;
}

function validateForm(values) {
  const errors = {
    street: values.street.length < 5 ? 'Enter a valid street address.' : '',
    city: values.city.length < 2 ? 'City is required.' : '',
    state: !values.state ? 'Country/State is required.' : '',
    zip: !/^\d{4,10}$/.test(values.zip) ? 'Enter a valid ZIP code.' : '',
    phone: !/^\d{7,15}$/.test(values.phone) ? 'Enter a valid phone number (7–15 digits).' : '',
  };
  Object.entries(errors).forEach(([name, message]) => {
    document.getElementById(`co-${name}-error`).textContent = message;
  });
  const firstInvalid = Object.keys(errors).find(name => errors[name]);
  if (firstInvalid) field(firstInvalid).focus();
  return !firstInvalid;
}

// One address string, as the original app stores it: street, apt, city, state zip [building, floor, landmark] (notes)
function buildAddress(v) {
  let address = v.street;
  if (v.apt) address += ', ' + v.apt;
  address += `, ${v.city}, ${v.state} ${v.zip}`;
  const extras = [v.building, v.floor, v.landmark].filter(Boolean).join(', ');
  if (extras) address += ` [${extras}]`;
  if (v.notes) address += ` (${v.notes})`;
  return address;
}

// Guests are sent to log in; keep what they typed so it is still there when they come back.
function saveDraft() {
  try { sessionStorage.setItem(DRAFT_KEY, JSON.stringify(readForm())); } catch (e) {}
}

function restoreDraft() {
  try {
    const draft = JSON.parse(sessionStorage.getItem(DRAFT_KEY) || 'null');
    sessionStorage.removeItem(DRAFT_KEY);
    if (draft) FORM_FIELDS.forEach(name => (field(name).value = draft[name] || ''));
  } catch (e) {}
}

// ── Placing the order ──

function updatePlaceOrderLabel() {
  const verb = selectedPaymentMethod() === 'gcash' ? 'Pay with GCash' : 'Place Order';
  document.getElementById('place-order-label').textContent = `${verb} - ${formatPrice(getCartTotal())}`;
}

function setPlacing(placing, message) {
  const btn = document.getElementById('place-order-btn');
  btn.disabled = placing;
  if (placing) {
    document.getElementById('place-order-label').textContent = message || 'Placing Order…';
  } else {
    updatePlaceOrderLabel();
  }
}

function showOrderSuccess(orderId) {
  document.getElementById('checkout-content').innerHTML = `
    <div class="success-card">
      <div class="success-icon">
        <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
      </div>
      <h2>Order Placed Successfully!</h2>
      <p>Order #${escapeHtml(String(orderId))} has been received and will be delivered soon.</p>
      <div class="success-actions">
        <a href="history.html" class="btn btn-secondary">View Order History</a>
        <a href="menu.html" class="btn btn-primary">Continue Shopping</a>
      </div>
    </div>`;
}

// The order exists but the gateway could not be reached. Say so plainly
// rather than pretending the order failed — it did not, and the customer
// needs to know it is sitting there unpaid.
function showPaymentUnavailable(orderId, error) {
  document.getElementById('checkout-content').innerHTML = `
    <div class="success-card">
      <h2>Order #${escapeHtml(String(orderId))} saved, but payment could not start</h2>
      <p>${escapeHtml(error || 'The payment provider did not respond.')}</p>
      <p>Your order is waiting in your history. You can try paying again from there.</p>
      <div class="success-actions">
        <a href="history.html" class="btn btn-primary">Go to Order History</a>
      </div>
    </div>`;
}

// ── Delivery pin ──

function setPin(lat, lng, label) {
  deliveryPin = { lat, lng };
  const position = [lat, lng];

  if (!pinMarker) {
    pinMarker = L.marker(position, { icon: ICON_HOME(), draggable: true }).addTo(checkoutMap);
    // Dragging is the authoritative input: a geocoder gets you to the street,
    // the customer knows which gate is theirs.
    pinMarker.on('dragend', () => {
      const { lat: dLat, lng: dLng } = pinMarker.getLatLng();
      deliveryPin = { lat: dLat, lng: dLng };
      describePin('Pin moved');
    });
  } else {
    pinMarker.setLatLng(position);
  }

  checkoutMap.setView(position, 17);
  describePin(label);
}

function describePin(label) {
  const el = document.getElementById('map-coords');
  if (!deliveryPin) {
    el.textContent = 'No location pinned yet — live tracking will be unavailable.';
    return;
  }
  const coords = `${deliveryPin.lat.toFixed(5)}, ${deliveryPin.lng.toFixed(5)}`;
  el.textContent = label ? `${label} · ${coords}` : coords;
}

async function searchForAddress() {
  const input = document.getElementById('map-search-input');
  const list = document.getElementById('map-results');
  const button = document.getElementById('map-search-btn');
  const query = input.value.trim();

  if (query.length < 3) {
    list.hidden = true;
    return;
  }

  button.disabled = true;
  button.textContent = 'Searching…';
  const results = await geocodeAddress(query);
  button.disabled = false;
  button.textContent = 'Search';

  if (!results.length) {
    list.innerHTML = '<li class="map-result-empty">No matches. Try a nearby landmark, or drag the pin yourself.</li>';
    list.hidden = false;
    return;
  }

  list.innerHTML = results
    .map((r, i) => `<li><button type="button" class="map-result" data-index="${i}">${escapeHtml(r.label)}</button></li>`)
    .join('');
  list.hidden = false;

  list.querySelectorAll('.map-result').forEach(btn => {
    btn.addEventListener('click', () => {
      const match = results[Number(btn.dataset.index)];
      setPin(match.lat, match.lng, 'Pinned');
      list.hidden = true;
    });
  });
}

function useCurrentLocation() {
  const button = document.getElementById('map-locate-btn');
  if (!navigator.geolocation) {
    describePin('Your browser cannot share a location');
    return;
  }
  button.disabled = true;
  button.textContent = 'Locating…';
  navigator.geolocation.getCurrentPosition(
    position => {
      button.disabled = false;
      button.textContent = 'Use my location';
      setPin(position.coords.latitude, position.coords.longitude, 'Current location');
    },
    () => {
      button.disabled = false;
      button.textContent = 'Use my location';
      describePin('Location permission denied — search or drag the pin instead');
    },
    { enableHighAccuracy: true, timeout: 10000 }
  );
}

function initCheckoutMap() {
  if (checkoutMap) {
    // Leaflet measures the container when it is created; if the section was
    // hidden at the time it renders as a grey box until told to re-measure.
    checkoutMap.invalidateSize();
    return;
  }
  checkoutMap = baseMap('checkout-map');

  // Clicking the map is the fastest way to correct a pin.
  checkoutMap.on('click', e => setPin(e.latlng.lat, e.latlng.lng, 'Pinned'));

  document.getElementById('map-search-btn').addEventListener('click', searchForAddress);
  document.getElementById('map-locate-btn').addEventListener('click', useCurrentLocation);
  document.getElementById('map-search-input').addEventListener('keydown', e => {
    if (e.key === 'Enter') {
      e.preventDefault();
      searchForAddress();
    }
  });

  setTimeout(() => checkoutMap.invalidateSize(), 0);
}

async function handlePlaceOrder() {
  const orderError = document.getElementById('order-error');
  orderError.textContent = '';

  if (!currentUser) {
    saveDraft();
    location.href = 'account.html?redirect=checkout.html';
    return;
  }

  const values = readForm();
  if (!validateForm(values) || cart.length === 0) return;

  const paymentMethod = selectedPaymentMethod();

  setPlacing(true);
  // Make sure the latest cart is saved before the server reads it.
  await saveQueue;
  const data = await api('save_order.php', {
    userId: currentUser.id,
    address: buildAddress(values),
    phone: values.phone,
    paymentMethod,
    lat: deliveryPin ? deliveryPin.lat : '',
    lng: deliveryPin ? deliveryPin.lng : '',
    items: cart.map(item => ({ menuItemId: item.id, name: item.name, price: item.price, quantity: item.quantity })),
  });

  if (!data.success) {
    setPlacing(false);
    orderError.textContent = data.error || 'Could not place your order. Please try again.';
    return;
  }

  // The server already emptied the saved cart.
  cart = [];
  updateCartBadge();

  if (paymentMethod !== 'gcash') {
    showOrderSuccess(data.orderId);
    return;
  }

  // Hand the customer over to the gateway. The order is already saved and
  // marked 'pending' payment, so nothing is lost if they abandon the page.
  setPlacing(true, 'Opening GCash…');
  const payment = await api('create_payment.php', { orderId: data.orderId });

  if (!payment.success || !payment.checkoutUrl) {
    showPaymentUnavailable(data.orderId, payment.error);
    return;
  }

  location.href = payment.checkoutUrl;
}

document.addEventListener('DOMContentLoaded', async () => {
  const [session, menu] = await Promise.all([sessionReady, api('menu_items.php')]);
  currentUser = session.user;

  // Use current prices and drop items that were removed from the menu.
  if (menu.success) {
    const removed = syncCartWithMenu(menu.items);
    if (removed.length) showToast(`No longer available, removed: ${removed.join(', ')}`);
  }
  renderCart();
  restoreDraft();

  // The map lives inside #checkout-details, which is hidden on an empty cart.
  if (cart.length) initCheckoutMap();

  document.getElementById('place-order-btn').addEventListener('click', handlePlaceOrder);

  const methods = document.getElementById('payment-methods');
  if (methods) {
    methods.addEventListener('change', () => {
      methods.querySelectorAll('.payment-method-card').forEach(card => {
        card.classList.toggle('selected', card.querySelector('input').checked);
      });
      updatePlaceOrderLabel();
    });
  }

  document.getElementById('checkout-items').addEventListener('click', e => {
    const btn = e.target.closest('[data-action]');
    if (!btn) return;
    const id = btn.closest('.checkout-item').dataset.id;
    const item = cart.find(i => i.id === id);
    if (!item) return;

    if (btn.dataset.action === 'increase') updateCartQuantity(id, item.quantity + 1);
    if (btn.dataset.action === 'decrease') updateCartQuantity(id, item.quantity - 1);
    if (btn.dataset.action === 'remove') {
      if (!confirm(`Remove ${item.name} from your cart?`)) return;
      removeFromCart(id);
    }
    renderCart();
  });
});
