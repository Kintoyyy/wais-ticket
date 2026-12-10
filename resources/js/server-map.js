// A map of one company's server locations, with Leaflet. Built into public/js by "npm run build:map".
import L from 'leaflet';
import css from 'leaflet/dist/leaflet.css?inline';

const COLORS = { down: '#dc2626', up: '#16a34a', unknown: '#6b7280' };

function addStyles() {
    if (document.getElementById('wt-leaflet')) return;
    const style = document.createElement('style');
    style.id = 'wt-leaflet';
    style.textContent = css;
    document.head.append(style);
}

/** Popup text is built from elements, never HTML, so names can't inject anything. */
function popup(place) {
    const box = document.createElement('div');
    const title = document.createElement('strong');
    title.textContent = place.name;
    box.append(title);

    const summary = document.createElement('div');
    summary.textContent = place.total === 0 ? 'No devices here yet.'
        : `${place.total} device${place.total === 1 ? '' : 's'}${place.down ? `, ${place.down} down` : ''}`;
    summary.style.opacity = '.7';
    box.append(summary);

    const list = document.createElement('ul');
    list.style.cssText = 'margin:.25rem 0 0;padding-left:1rem;max-height:12rem;overflow:auto';
    for (const device of place.devices) {
        const item = document.createElement('li');
        const link = document.createElement('a');
        link.href = device.url;
        link.textContent = device.name;
        link.style.textDecoration = 'underline';
        item.append(link);
        if (device.up === false) {
            const down = document.createElement('span');
            down.textContent = ' down';
            down.style.color = COLORS.down;
            item.append(down);
        }
        list.append(item);
    }
    if (place.devices.length) box.append(list);

    return box;
}

export function show(element, places) {
    addStyles();
    element._map?.remove();

    const map = L.map(element, { scrollWheelZoom: false });
    element._map = map;
    L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        // The site sends no referrer by default, and OpenStreetMap blocks tile requests without one. Only our address is sent, never the page.
        referrerPolicy: 'strict-origin-when-cross-origin',
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
    }).addTo(map);

    const points = places.map((place) => {
        const color = place.down ? COLORS.down : (place.total && place.up === place.total ? COLORS.up : COLORS.unknown);
        L.circleMarker([place.lat, place.lng], { radius: 9, color: '#fff', weight: 2, fillColor: color, fillOpacity: 1 })
            .bindTooltip(place.name)
            .bindPopup(() => popup(place))
            .addTo(map);
        return [place.lat, place.lng];
    });

    if (points.length === 1) map.setView(points[0], 14);
    else map.fitBounds(points, { padding: [30, 30], maxZoom: 15 });

    // Sections can open after the map is drawn, at a size it didn't know.
    new ResizeObserver(() => map.invalidateSize()).observe(element);
}
