import ApexCharts from 'apexcharts';

const instances = new Map();

function isDarkMode() {
    return (
        document.documentElement.classList.contains('dark') ||
        document.body.classList.contains('dark')
    );
}

function getThemeOptions() {
    const dark = isDarkMode();

    return {
        theme: { mode: dark ? 'dark' : 'light' },
        chart: { foreColor: dark ? '#a1a1aa' : '#71717a' },
        tooltip: { theme: dark ? 'dark' : 'light' },
    };
}

function initializeChart(element) {
    if (instances.has(element)) return;

    let options = {};
    let series = [];

    try {
        options = JSON.parse(element.dataset.options || '{}');
        series = JSON.parse(element.dataset.series || '[]');
    } catch (error) {
        console.error('Invalid ApexCharts configuration:', error);
        return;
    }

    const theme = getThemeOptions();

    const chart = new ApexCharts(element, {
        ...options,
        series,
        chart: {
            ...options.chart,
            type: element.dataset.type || 'line',
            height: element.dataset.height || 320,
            foreColor: theme.chart.foreColor,
            toolbar: {
                show: false,
                ...options.chart?.toolbar,
            },
            animations: {
                enabled: true,
                ...options.chart?.animations,
            },
        },
        theme: theme.theme,
        tooltip: {
            ...options.tooltip,
            theme: theme.tooltip.theme,
        },
    });

    instances.set(element, chart);

    chart.render().catch((error) => {
        instances.delete(element);
        console.error('Failed to render ApexCharts chart:', error);
    });
}

function initializeCharts() {
    document.querySelectorAll('[data-apex-chart]').forEach(initializeChart);
}

function destroyRemovedCharts() {
    for (const [element, chart] of instances) {
        if (!element.isConnected) {
            chart.destroy();
            instances.delete(element);
        }
    }
}

async function updateChart(event) {
    const { id, series, options } = event.detail || {};
    const element = id ? document.getElementById(id) : null;
    const chart = element ? instances.get(element) : null;

    if (!chart) return;

    if (series !== undefined) await chart.updateSeries(series);
    if (options !== undefined) await chart.updateOptions(options);
}

function refreshChartThemes() {
    const theme = getThemeOptions();

    for (const chart of instances.values()) {
        chart.updateOptions({
            chart: theme.chart,
            theme: theme.theme,
            tooltip: theme.tooltip,
        });
    }
}

function startChartManager() {
    initializeCharts();

    document.addEventListener('livewire:navigated', () => {
        destroyRemovedCharts();
        initializeCharts();
    });

    document.addEventListener('livewire:initialized', initializeCharts);

    window.addEventListener('habivanta:chart-update', updateChart);

    const themeObserver = new MutationObserver(refreshChartThemes);

    themeObserver.observe(document.documentElement, {
        attributes: true,
        attributeFilter: ['class'],
    });

    themeObserver.observe(document.body, {
        attributes: true,
        attributeFilter: ['class'],
    });

    const chartObserver = new MutationObserver(() => {
        destroyRemovedCharts();
        initializeCharts();
    });

    chartObserver.observe(document.body, {
        childList: true,
        subtree: true,
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', startChartManager, { once: true });
} else {
    startChartManager();
}