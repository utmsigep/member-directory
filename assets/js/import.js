const container = document.getElementById('importProgress');

if (container) {
  const bar = container.querySelector('.progress-bar');
  const label = container.querySelector('[data-progress-label]');

  const poll = async () => {
    try {
      const response = await fetch(container.dataset.statusUrl, { headers: { Accept: 'application/json' } });
      const job = await response.json();
      if (job.finished) {
        window.location.assign(job.resultUrl);
        return;
      }
      if (job.status === 'saving') {
        bar.style.width = '100%';
        label.textContent = 'Saving changes and geocoding addresses…';
      } else if (job.status === 'processing' && job.totalRows > 0) {
        bar.style.width = `${Math.round((job.processedRows / job.totalRows) * 100)}%`;
        label.textContent = `Checking rows: ${job.processedRows} of ${job.totalRows}`;
      }
    } catch (e) {
      label.textContent = 'Lost contact with the server, retrying…';
    }
    setTimeout(poll, 2000);
  };

  poll();
}
