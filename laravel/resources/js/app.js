// Chart.js and html-to-image are bundled here instead of loaded from a CDN.
// Module scripts run before DOMContentLoaded, so both are ready before Alpine (from Livewire) starts.
import Chart from 'chart.js/auto';
import * as htmlToImage from 'html-to-image';

Chart.defaults.font.family = "'Inter', ui-sans-serif, system-ui, sans-serif";
Chart.defaults.font.size = 12;
Chart.defaults.color = '#71717a';
Chart.defaults.borderColor = '#27272a';
Chart.defaults.animation = false;
Chart.defaults.plugins.legend.display = false;
Object.assign(Chart.defaults.plugins.tooltip, {
    backgroundColor: '#18181b',
    borderColor: '#27272a',
    borderWidth: 1,
    titleColor: '#fafafa',
    bodyColor: '#d4d4d8',
    padding: 12,
    cornerRadius: 6,
    displayColors: false,
});

window.Chart = Chart;
window.htmlToImage = htmlToImage;
