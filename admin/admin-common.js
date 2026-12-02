// Shared helpers for the admin pages.
//
// There is no separate admin login. The admin panel uses the same bearer
// token as the storefront and the server checks `role` on every request —
// one identity, authorization decided by role. The checks below only control
// what the page SHOWS; `api/admin.php` re-checks on every call, because
// anything the browser decides can be edited by whoever owns the browser.

const TOKEN_KEY = 'craveh-token';
const STATUSES = ['pending', 'confirmed', 'preparing', 'out_for_delivery', 'delivered', 'cancelled'];
const TERMINAL = ['delivered', 'cancelled'];

function getToken() {
  try {
    return localStorage.getItem(TOKEN_KEY);
  } catch (e) {
    return null;
  }
}

function clearToken() {
  try {
    localStorage.removeItem(TOKEN_KEY);
  } catch (e) {}
}

function authHeaders(extra) {
  const headers = Object.assign({}, extra || {});
  const token = getToken();
  if (token) headers.Authorization = 'Bearer ' + token;
  return headers;
}

function isTerminal(status) {
  return TERMINAL.includes(status);
}

function fmt(value) {
  return String(value || '').replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase()).replace(/ For /g, ' for ');
}

function esc(value) {
  return String(value ?? '').replace(/[&<>"']/g, c =>
    ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

// MySQL returns "YYYY-MM-DD HH:MM:SS"; Safari will not parse that with a space.
function fmtDate(value) {
  const date = new Date(String(value || '').replace(' ', 'T'));
  if (isNaN(date.getTime())) return '';
  return date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })
    + ' · ' + date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
}

function sendToLogin() {
  clearToken();
  location.href = '../account.html';
}

async function adminApi(action, body) {
  try {
    const options = body
      ? {
          method: 'POST',
          credentials: 'same-origin',
          headers: authHeaders({ 'Content-Type': 'application/json' }),
          body: JSON.stringify(body),
        }
      : { credentials: 'same-origin', headers: authHeaders() };

    const res = await fetch(`../api/admin.php?action=${action}`, options);
    const data = await res.json();

    // 401: the token expired or there isn't one. 403: a real account that is
    // not an administrator — or was one until a moment ago.
    if (res.status === 401 || res.status === 403) {
      sendToLogin();
      return { success: false, error: data.error || 'Access denied' };
    }
    return data;
  } catch (e) {
    return { success: false, error: 'Could not reach the server' };
  }
}

async function requireAdminSession() {
  if (!getToken()) {
    sendToLogin();
    return false;
  }
  try {
    const res = await fetch('../api/session.php', {
      credentials: 'same-origin',
      headers: authHeaders(),
    });
    const data = await res.json();
    if (!data.user) {
      sendToLogin();
      return false;
    }
    const nameEl = document.getElementById('adminName');
    const name = String(data.user.name || '').trim();
    if (nameEl && name) {
      nameEl.innerHTML = `<span class="admin-user-avatar">${esc(name.charAt(0).toUpperCase())}</span>`
        + `<span class="admin-user-name">${esc(name)}</span>`;
      nameEl.removeAttribute('data-empty');
    }
    // Whether this user is actually an administrator is settled by the first
    // real API call, which adminApi() redirects on if it comes back 403.
    return true;
  } catch (e) {
    sendToLogin();
    return false;
  }
}

function showMessage(message, type) {
  const container = document.getElementById('messageContainer');
  if (!container) return;
  container.innerHTML = `<div class="admin-msg admin-msg-${type}">${esc(message)}</div>`;
  setTimeout(() => (container.innerHTML = ''), 5000);
}

async function adminLogout() {
  if (!confirm('Are you sure you want to logout?')) return;
  await fetch('../api/logout.php', {
    method: 'POST',
    credentials: 'same-origin',
    headers: authHeaders({ 'Content-Type': 'application/json' }),
    body: '{}',
  });
  sendToLogin();
}
