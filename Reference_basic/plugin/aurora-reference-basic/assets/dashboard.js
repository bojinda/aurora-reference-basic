(function () {
    'use strict';
    const preferredMode = document.getElementById('aurora-research-default');
    const modeDescription = document.getElementById('aurora-research-default-description');
    if (preferredMode && modeDescription) {
        preferredMode.addEventListener('change', () => {
            modeDescription.textContent = preferredMode.selectedOptions[0].dataset.description;
        });
    }
}());
