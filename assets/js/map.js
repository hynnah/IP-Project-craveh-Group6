// Shared map helpers — Leaflet over OpenStreetMap.
//
// Deliberately key-free: tiles from OSM, geocoding from Nominatim, routing
// from the public OSRM server. Nothing here needs an account or a billing
// card, so nothing can fail mid-demo because of a quota or an expired key.
//
// Nominatim's usage policy asks for no more than one request per second and
// no search-as-you-type, so geocoding only runs on an explicit action.

const OSM_TILES = 'https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png';
const OSM_ATTRIBUTION = '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors';
const NOMINATIM_URL = 'https://nominatim.openstreetmap.org/search';
const OSRM_URL = 'https://router.project-osrm.org/route/v1/driving/';

// Cebu, so a map with nothing pinned still opens somewhere useful.
const DEFAULT_CENTER = [10.3157, 123.8854];

function baseMap(elementId, center = DEFAULT_CENTER, zoom = 14) {
  const map = L.map(elementId, { scrollWheelZoom: false }).setView(center, zoom);
  L.tileLayer(OSM_TILES, { attribution: OSM_ATTRIBUTION, maxZoom: 19 }).addTo(map);
  return map;
}

// Coloured pin, so restaurant / courier / destination are told apart without
// loading three image files.
function pinIcon(color, glyph) {
  return L.divIcon({
    className: 'map-pin',
    html: `<div class="map-pin-inner" style="background:${color}">${glyph}</div>`,
    iconSize: [30, 30],
    iconAnchor: [15, 15],
  });
}

const ICON_STORE = () => pinIcon('#e8590c', '🍳');
const ICON_COURIER = () => pinIcon('#1971c2', '🛵');
const ICON_HOME = () => pinIcon('#2f9e44', '📍');

/** Address text → candidate coordinates. Returns [] on failure. */
async function geocodeAddress(query) {
  if (!query || query.trim().length < 3) return [];
  const params = new URLSearchParams({
    format: 'json',
    q: query,
    limit: '5',
    countrycodes: 'ph',
    addressdetails: '1',
  });
  try {
    const res = await fetch(`${NOMINATIM_URL}?${params}`);
    if (!res.ok) return [];
    const results = await res.json();
    return results.map(r => ({
      label: r.display_name,
      lat: parseFloat(r.lat),
      lng: parseFloat(r.lon),
    }));
  } catch (e) {
    return [];
  }
}

/**
 * Road route between two points as [[lat, lng], ...].
 * Falls back to a straight line — a demo should degrade to a worse-looking
 * map, not a broken one.
 */
async function fetchRoute(from, to) {
  const straightLine = [[from.lat, from.lng], [to.lat, to.lng]];
  try {
    const url = `${OSRM_URL}${from.lng},${from.lat};${to.lng},${to.lat}?overview=full&geometries=geojson`;
    const res = await fetch(url);
    if (!res.ok) return straightLine;
    const data = await res.json();
    const coords = data?.routes?.[0]?.geometry?.coordinates;
    if (!Array.isArray(coords) || coords.length < 2) return straightLine;
    // GeoJSON is [lng, lat]; Leaflet wants [lat, lng].
    return coords.map(([lng, lat]) => [lat, lng]);
  } catch (e) {
    return straightLine;
  }
}

/**
 * The point `progress` (0..1) of the way along a route, measured by distance
 * rather than by number of points — otherwise the marker would crawl through
 * dense corners and leap down straight stretches.
 */
function pointAlongRoute(route, progress) {
  if (!route.length) return null;
  if (progress <= 0) return route[0];
  if (progress >= 1) return route[route.length - 1];

  const segments = [];
  let total = 0;
  for (let i = 1; i < route.length; i++) {
    const d = Math.hypot(route[i][0] - route[i - 1][0], route[i][1] - route[i - 1][1]);
    segments.push(d);
    total += d;
  }
  if (total === 0) return route[0];

  let target = total * progress;
  for (let i = 0; i < segments.length; i++) {
    if (target <= segments[i]) {
      const f = segments[i] === 0 ? 0 : target / segments[i];
      return [
        route[i][0] + (route[i + 1][0] - route[i][0]) * f,
        route[i][1] + (route[i + 1][1] - route[i][1]) * f,
      ];
    }
    target -= segments[i];
  }
  return route[route.length - 1];
}
