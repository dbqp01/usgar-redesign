import type * as Leaflet from 'leaflet';
import 'leaflet/dist/leaflet.css';

let leafletPromise: Promise<typeof Leaflet> | null = null;

export interface MapPOI {
  id: string;
  name: string;
  lat: number;
  lng: number;
  timeText: string;
}

export async function initLocationMap(
  container: HTMLElement,
  lat: number,
  lng: number,
  pois: MapPOI[] = []
): Promise<() => void> {
  // Parchment shimmer until the first tiles land; timeout so a failed load or
  // a failed Leaflet import never leaves the section blank. Set before the
  // await: a rejected import would otherwise skip the fallback.
  const markReady = () => container.classList.add('is-map-ready');
  const readyTimer = setTimeout(markReady, 8000);

  const L = await (leafletPromise ??= import('leaflet'));

  const map = L.map(container, {
    center: [lat, lng],
    zoom: 15,
    // En touch el drag del mapa roba el scroll vertical de la página (queja
    // del dueño: "Nearby no permite bajar en celular"). El mapa
    // queda estático en táctil; la navegación va por los links a Google Maps.
    dragging: !L.Browser.touch,
    scrollWheelZoom: false,
    doubleClickZoom: true,
    touchZoom: !L.Browser.touch,
    zoomControl: false,
    keyboard: false,
    attributionControl: false,
  });

  // OSM policy: use exactly this apex host, no subdomains; OSM may withdraw
  // other subdomains at any time. CSP img-src in public/.htaccess and
  // app/Core/Middleware.php allows this exact host.
  const tiles = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
  }).addTo(map);

  tiles.once('load', markReady);

  // OSM policy: attribution must stay visible.
  L.control.attribution({ position: 'bottomright', prefix: false }).addTo(map);

  // Zoom control at top right, clear of the directions CTA (bottom left).
  L.control.zoom({ position: 'topright' }).addTo(map);

  // Hotel Pin: brand purple core, gold ring and radar pulse, white halo so it
  // reads over the warm OSM tiles.
  const mainIcon = L.divIcon({
    // Keep the original public selector as a compatibility alias for existing
    // E2E/integration consumers while retaining the more specific class for
    // current styling hooks.
    className: 'usgar-marker usgar-hotel-marker',
    html: `
      <div class="relative flex items-center justify-center cursor-pointer group">
        <span class="absolute h-8 w-8 rounded-full border-2 border-secondary bg-primary/90 shadow-[0_0_0_3px_rgba(255,255,255,0.92),0_3px_14px_rgba(0,0,0,0.35)]"></span>
        <span class="absolute h-2.5 w-2.5 rounded-full bg-gold-vibrant shadow-[0_0_0_1.5px_rgba(46,26,56,0.65)]"></span>
        <span class="absolute inline-flex h-11 w-11 animate-ping rounded-full bg-secondary/35 opacity-70"></span>
      </div>
    `,
    iconSize: [44, 44],
    iconAnchor: [22, 22],
    popupAnchor: [0, -26],
  });

  const hotelMarker = L.marker([lat, lng], { icon: mainIcon }).addTo(map);

  const popupHtml = `
    <div class="p-2 font-sans max-w-[200px]">
      <div class="text-secondary-dark font-mono text-[10px] tracking-widest uppercase font-semibold">Boutique Hotel</div>
      <h4 class="font-serif text-base font-bold text-stone-900 mt-0.5">USGAR Hotels</h4>
      <p class="text-xs text-stone-600 mt-1 leading-tight">759 Calle Hospital, San Pedro, Cusco</p>
    </div>
  `;
  hotelMarker.bindPopup(popupHtml, {
    className: 'usgar-leaflet-popup',
    closeButton: false,
  });

  // Secondary POI Markers (numerados 01/02/03, conectados a la lista lateral)
  const poiMarkers = new Map<string, Leaflet.Marker>();

  pois.forEach((poi, i) => {
    const poiIcon = L.divIcon({
      className: 'usgar-poi-marker',
      html: `
        <div class="group relative flex items-center justify-center transition-transform hover:scale-125 cursor-pointer" data-poi-id="${poi.id}">
          <div class="h-5 w-5 rounded-full bg-gold-vibrant text-primary-dark text-[10px] font-bold flex items-center justify-center border border-white shadow-[0_1px_6px_rgba(0,0,0,0.35)]">${String(i + 1).padStart(2, '0')}</div>
        </div>
      `,
      iconSize: [20, 20],
      iconAnchor: [10, 10],
    });

    const marker = L.marker([poi.lat, poi.lng], { icon: poiIcon })
      .addTo(map)
      .bindTooltip(`<span class="font-sans text-xs font-semibold px-2 py-1 text-stone-900">${poi.name} · ${poi.timeText}</span>`, {
        direction: 'top',
        offset: [0, -8],
        className: 'usgar-leaflet-tooltip',
      });

    poiMarkers.set(poi.id, marker);
  });

  // Attach hover handlers for POI list elements if present
  const poiListElements = document.querySelectorAll('[data-map-poi]');
  poiListElements.forEach((el) => {
    const poiId = el.getAttribute('data-map-poi');
    if (!poiId) return;
    const targetMarker = poiMarkers.get(poiId);
    if (!targetMarker) return;

    el.addEventListener('mouseenter', () => {
      targetMarker.openTooltip();
    });
    el.addEventListener('mouseleave', () => {
      targetMarker.closeTooltip();
    });
    // Click: el elemento es un <a> a Google Maps del POI (LocationMap.astro) —
    // la navegación la maneja el navegador, sin panTo propio.
  });

  const resizeObserver = typeof ResizeObserver !== 'undefined'
    ? new ResizeObserver(() => map.invalidateSize({ pan: false }))
    : null;
  resizeObserver?.observe(container);
  requestAnimationFrame(() => map.invalidateSize({ pan: false }));

  return () => {
    clearTimeout(readyTimer);
    poiListElements.forEach((el) => {
      const clone = el.cloneNode(true);
      el.parentNode?.replaceChild(clone, el);
    });
    resizeObserver?.disconnect();
    map.remove();
  };
}
