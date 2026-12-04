// Global Chart.js theme from FitSmart tokens. Re-applies when the theme is switched.
(function () {
  const v = (n) => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
  function palette() {
    return [v('--fm-primary'), v('--fm-teal'), v('--fm-protein'), v('--fm-calories'), v('--fm-fat'), v('--fm-carbs'), v('--fm-water')];
  }
  function applyDefaults() {
    Chart.defaults.font.family = v('--fm-font');
    Chart.defaults.font.size = 12;
    Chart.defaults.color = v('--fm-text-2');
    Chart.defaults.borderColor = v('--fm-border');
  }
  applyDefaults();
  Chart.defaults.plugins.legend.labels.usePointStyle = true;
  Chart.defaults.maintainAspectRatio = false;
  Chart.defaults.scale.grid.drawTicks = false;

  window.FM = {
    palette: palette(),
    inr: (n) => '₹' + Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 }),
    tooltipInr: { callbacks: { label: (c) => (c.dataset.label ? c.dataset.label + ': ' : '') + '₹' + Number(c.parsed.y ?? c.parsed).toLocaleString('en-IN') } },
  };

  // Swap the palette colours inside existing charts when the theme changes.
  document.addEventListener('fs-themechange', function () {
    const before = window.FM.palette;
    applyDefaults();
    const after = palette();
    window.FM.palette = after;
    const swap = (c) => {
      if (typeof c !== 'string') return c;
      const i = before.indexOf(c);
      return i >= 0 ? after[i] : c;
    };
    Object.values(Chart.instances || {}).forEach(function (ch) {
      ch.data.datasets.forEach(function (ds) {
        ['borderColor', 'backgroundColor', 'pointBackgroundColor'].forEach(function (k) {
          if (Array.isArray(ds[k])) ds[k] = ds[k].map(swap); else ds[k] = swap(ds[k]);
        });
      });
      ['x', 'y'].forEach(function (a) {
        if (ch.options.scales && ch.options.scales[a]) {
          ch.options.scales[a].ticks = Object.assign({}, ch.options.scales[a].ticks, { color: v('--fm-text-2') });
          ch.options.scales[a].grid = Object.assign({}, ch.options.scales[a].grid, { color: v('--fm-border') });
        }
      });
      if (ch.options.plugins && ch.options.plugins.legend) {
        ch.options.plugins.legend.labels = Object.assign({}, ch.options.plugins.legend.labels, { color: v('--fm-text-2') });
      }
      ch.update('none');
    });
  });
})();
