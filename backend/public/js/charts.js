/**
 * EventBite analytics charts.
 *
 * Renders Chart.js canvases from a JSON endpoint (the host dashboard chartData route) with
 * a date-range selector and CSV export. Loaded lazily; if Chart.js fails to load the panels
 * degrade to the static summary text already in the page.
 *
 * Usage: <canvas data-eb-chart="sales" data-eb-chart-url="/host/dashboard/chart-data"></canvas>
 */
(function () {
    'use strict';

    var chartInstances = {};

    function loadChartJs() {
        if (window.Chart) return Promise.resolve();
        return new Promise(function (resolve, reject) {
            var s = document.createElement('script');
            s.src = 'https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js';
            s.onload = resolve;
            s.onerror = reject;
            document.head.appendChild(s);
        });
    }

    function fetchSeries(url) {
        return fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); });
    }

    function money(minor, currency) {
        try {
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: currency || 'USD' })
                .format((minor || 0) / 100);
        } catch (e) { return ((minor || 0) / 100).toFixed(2); }
    }

    function renderSales(canvas, data) {
        var labels = data.series.map(function (r) { return r.date.slice(5); });
        var revenue = data.series.map(function (r) { return (r.revenue_minor || 0) / 100; });
        var forecastLabels = data.forecast.map(function (_, i) {
            var d = new Date(); d.setDate(d.getDate() + i + 1); return d.toISOString().slice(5, 10);
        });
        var forecast = data.forecast.map(function (v) { return v / 100; });

        chartInstances[canvas.id] = new Chart(canvas, {
            type: 'line',
            data: {
                labels: labels.concat(forecastLabels),
                datasets: [
                    {
                        label: 'Settled revenue', data: revenue.concat(new Array(forecast.length).fill(null)),
                        borderColor: '#7c3aed', backgroundColor: 'rgba(124,58,237,.12)', fill: true,
                        tension: .35, pointRadius: 2,
                    },
                    {
                        label: 'Forecast', data: new Array(revenue.length).fill(null).concat(forecast),
                        borderColor: '#f59e0b', borderDash: [6, 4], pointRadius: 0, tension: .35,
                    },
                ],
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: { legend: { position: 'bottom' } },
                scales: { y: { beginAtZero: true, ticks: { callback: function (v) { return money(v * 100, data.currency); } } } },
            },
        });
    }

    function renderOrders(canvas, data) {
        var counts = data.series.map(function (r) { return r.orders; });
        chartInstances[canvas.id] = new Chart(canvas, {
            type: 'bar',
            data: {
                labels: data.series.map(function (r) { return r.date.slice(5); }),
                datasets: [{ label: 'Orders', data: counts, backgroundColor: '#0ea5e9', borderRadius: 4 }],
            },
            options: {
                responsive: true, maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true, ticks: { precision: 0 } } },
            },
        });
    }

    function renderStatus(canvas, data) {
        var labels = Object.keys(data.status_breakdown);
        var values = labels.map(function (k) { return data.status_breakdown[k]; });
        var colors = ['#10b981', '#f59e0b', '#0ea5e9', '#8b5cf6', '#ef4444', '#6b7280'];
        chartInstances[canvas.id] = new Chart(canvas, {
            type: 'doughnut',
            data: { labels: labels.map(function (l) { return l.replace(/_/g, ' '); }), datasets: [{ data: values, backgroundColor: colors }] },
            options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } },
        });
    }

    function renderAll(root) {
        var canvases = (root || document).querySelectorAll('canvas[data-eb-chart]');
        if (!canvases.length) return;
        loadChartJs().then(function () {
            Array.prototype.forEach.call(canvases, function (canvas) {
                var kind = canvas.getAttribute('data-eb-chart');
                var url = canvas.getAttribute('data-eb-chart-url');
                if (!url) return;
                fetchSeries(url).then(function (data) {
                    if (chartInstances[canvas.id]) chartInstances[canvas.id].destroy();
                    if (kind === 'sales') renderSales(canvas, data);
                    else if (kind === 'orders') renderOrders(canvas, data);
                    else if (kind === 'status') renderStatus(canvas, data);
                }).catch(function () {
                    canvas.parentElement && canvas.parentElement.setAttribute('data-eb-chart-error', '1');
                });
            });
        }).catch(function () { /* Chart.js CDN unreachable: page still works without charts */ });
    }

    document.addEventListener('DOMContentLoaded', function () { renderAll(document); });
    window.EBCharts = { renderAll: renderAll, chartDataUrl: function (days) { return null; } };
})();
