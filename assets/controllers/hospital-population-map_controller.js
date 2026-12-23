import { Controller } from '@hotwired/stimulus';
import L from 'leaflet';
import {
    createLeafletMap,
    destroyLeafletMap,
    ensureContainerSize,
    invalidateMapSize,
    prepareMapContainer,
    scheduleInvalidateSize,
} from '../js/geo-map/createMap.js';
import { addBoundaryAttributions, loadGeoJson } from '../js/geo-map/loadGeoJson.js';
import { hospitalPinIcon } from '../js/geo-map/hospitalPin.js';
import { isNeighbourArea, NEIGHBOUR_AREA_DASH } from '../js/geo-map/choropleth.js';
import { hospitalPopulationTooltipContent } from '../js/geo-map/hospitalPopulationTooltip.js';
import { renderMapError } from '../js/geo-map/renderMapError.js';
import { formatCount, formatShare } from '../lib/format-number.js';

const PARTICIPATING_PIN_COLOR = '#1864ab';
const REFERENCE_PIN_COLOR = '#868e96';

/* stimulusFetch: 'lazy' */
export default class extends Controller {
    static values = {
        payload: Object,
        geoUrl: String,
        errorText: String,
        tierLabel: { type: String, default: 'Tier' },
        locationLabel: { type: String, default: 'Location' },
        bedsLabel: { type: String, default: 'Beds' },
        allHospitalsLabel: { type: String, default: 'All' },
        participantsLabel: { type: String, default: 'Participants' },
        coverageLabel: { type: String, default: 'Coverage' },
    };

    static targets = ['mapContainer'];

    connect() {
        this.geoJsonCache = null;
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        this.boundInvalidateSize = this.invalidateMapSize.bind(this);
        window.addEventListener('resize', this.boundInvalidateSize);
        void this.renderMap(this._renderGeneration);
    }

    disconnect() {
        this._renderGeneration = (this._renderGeneration ?? 0) + 1;
        window.removeEventListener('resize', this.boundInvalidateSize);
        this.destroyMap();
    }

    async renderMap(generation) {
        if (!this.hasMapContainerTarget) {
            return;
        }

        try {
            const geojson = await this.loadGeoJson();
            if (generation !== this._renderGeneration) {
                return;
            }

            this.destroyMap();
            prepareMapContainer(this.mapContainerTarget);
            ensureContainerSize(
                this.mapContainerTarget,
                '.hospital-population-map-frame, .case-flow-map-square',
            );

            this.map = createLeafletMap(this.mapContainerTarget, { scrollWheelZoom: true });

            this.geoLayer = L.geoJSON(geojson, {
                style: (feature) => this.styleForFeature(feature),
                onEachFeature: (feature, layer) => this.bindFeatureTooltip(feature, layer),
            }).addTo(this.map);

            addBoundaryAttributions(this.map, geojson);
            this.renderMarkers();

            const focusBounds = this.focusBounds();
            if (focusBounds?.isValid()) {
                this.map.fitBounds(focusBounds, { padding: [16, 16] });
            } else {
                this.map.setView([51.1, 10.4], 6);
            }

            this.scheduleInvalidateSize();
        } catch (error) {
            this.showMapError(error);
        }
    }

    /** Areas with hospitals and participating hospitals; neighbouring areas and reference pins do not widen the view. */
    focusBounds() {
        const bounds = L.latLngBounds([]);
        this.geoLayer.eachLayer((layer) => {
            if (!isNeighbourArea(layer.feature)) {
                bounds.extend(layer.getBounds());
            }
        });
        for (const marker of this.payloadValue?.markers ?? []) {
            if (marker.isParticipating) {
                bounds.extend([marker.lat, marker.lng]);
            }
        }

        return bounds;
    }

    renderMarkers() {
        const markers = this.payloadValue?.markers ?? [];
        this.markerLayer = L.layerGroup().addTo(this.map);

        markers.forEach((marker) => {
            const pin = L.marker([marker.lat, marker.lng], {
                icon: this.hospitalPinIcon(marker.isParticipating),
            });

            pin.bindTooltip(this.hospitalTooltipContent(marker), { sticky: true });

            this.markerLayer.addLayer(pin);
        });
    }

    hospitalPinIcon(isParticipating) {
        const color = isParticipating ? PARTICIPATING_PIN_COLOR : REFERENCE_PIN_COLOR;

        if (!this.cachedHospitalPinIcons) {
            this.cachedHospitalPinIcons = new Map();
        }

        if (this.cachedHospitalPinIcons.has(color)) {
            return this.cachedHospitalPinIcons.get(color);
        }

        const icon = hospitalPinIcon({
            color,
            className: 'hospital-population-map-pin',
            size: 22,
        });

        this.cachedHospitalPinIcons.set(color, icon);

        return icon;
    }

    hospitalTooltipContent(marker) {
        return hospitalPopulationTooltipContent(marker, {
            tier: this.tierLabelValue,
            location: this.locationLabelValue,
            beds: this.bedsLabelValue,
        });
    }

    choroplethByKey() {
        const features = this.payloadValue?.choropleth ?? [];
        const byKey = new Map();

        features.forEach((feature) => {
            byKey.set(feature.geoFeatureKey, feature);
        });

        return byKey;
    }

    styleForFeature(feature) {
        const key = feature.properties?.key ?? '';
        const entry = this.choroplethByKey().get(key);

        const dashArray = isNeighbourArea(feature) ? NEIGHBOUR_AREA_DASH : null;

        if (!entry) {
            return {
                fillColor: '#e9ecef',
                weight: 1.5,
                opacity: 1,
                color: '#343a40',
                fillOpacity: isNeighbourArea(feature) ? 0.1 : 0.25,
                dashArray,
            };
        }

        return {
            fillColor: this.colorForCoverage(entry.coverage),
            weight: 1.5,
            opacity: 1,
            color: '#343a40',
            fillOpacity: 0.35,
            dashArray,
        };
    }

    bindFeatureTooltip(feature, layer) {
        const key = feature.properties?.key ?? '';
        const entry = this.choroplethByKey().get(key);
        const name = feature.properties?.name ?? entry?.landkreis ?? key;

        if (!entry) {
            layer.bindTooltip(`${name}: n/a`, { sticky: true });
            return;
        }

        layer.bindTooltip(
            `<strong>${name}</strong><br/>${this.allHospitalsLabelValue}: ${formatCount(entry.population)}<br/>${this.participantsLabelValue}: ${formatCount(entry.participants)}<br/>${this.coverageLabelValue}: ${formatShare(entry.coverage * 100)}`,
            { sticky: true },
        );
    }

    colorForCoverage(coverage) {
        const ratio = Math.max(0, Math.min(1, coverage));
        if (ratio < 0.33) {
            return '#d63939';
        }
        if (ratio < 0.66) {
            return '#f59f00';
        }

        return '#2fb344';
    }

    async loadGeoJson() {
        if (this.geoJsonCache) {
            return this.geoJsonCache;
        }

        this.geoJsonCache = await loadGeoJson(this.geoUrlValue);

        return this.geoJsonCache;
    }

    scheduleInvalidateSize() {
        scheduleInvalidateSize(this.map);
    }

    invalidateMapSize() {
        invalidateMapSize(this.map);
    }

    destroyMap() {
        destroyLeafletMap(this.map);
        this.map = null;
        this.geoLayer = null;
        this.markerLayer = null;
        this.cachedHospitalPinIcons = null;
    }

    showMapError(error) {
        if (!this.hasMapContainerTarget) {
            return;
        }

        renderMapError(this.mapContainerTarget, this.errorTextValue, error);
    }
}
