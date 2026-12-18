// Function to initialize affiliations autocomplete
function initializeAffiliationsAutocomplete() {
    const affiliationsElement = document.getElementById('affiliations');
    if (!affiliationsElement) return;

    // Check if already initialized
    if (affiliationsElement.dataset.autocompleteInitialized) return;
    affiliationsElement.dataset.autocompleteInitialized = 'true';

    let cache = new Map();
    let cacheAcronym = [];
    let flagAddPreviousAffiliationWithNew = 0;
    let currentResults = [];
    let activeIndex = -1;
    let resultsContainer = null;
    let statusRegion = null;
    let searchSeq = 0;

    const LISTBOX_ID = 'affiliations-results';

    function translate(text) {
        return typeof window.translate === 'function'
            ? window.translate(text)
            : text;
    }

    function ensureStatusRegion() {
        if (statusRegion) {
            return statusRegion;
        }
        statusRegion = document.createElement('div');
        statusRegion.id = 'affiliations-status';
        statusRegion.className = 'sr-only';
        statusRegion.setAttribute('aria-live', 'polite');
        statusRegion.setAttribute('aria-atomic', 'true');
        affiliationsElement.parentNode.appendChild(statusRegion);
        return statusRegion;
    }

    function announceStatus(message) {
        const region = ensureStatusRegion();
        region.textContent = '';
        region.textContent = message;
    }

    function initComboboxAria() {
        affiliationsElement.setAttribute('role', 'combobox');
        affiliationsElement.setAttribute('aria-autocomplete', 'list');
        affiliationsElement.setAttribute('aria-expanded', 'false');
        // The listbox must exist (hidden) for aria-controls to point to a real element
        if (!resultsContainer) {
            createResultsContainer();
        }
        affiliationsElement.setAttribute('aria-controls', LISTBOX_ID);
        ensureStatusRegion();
    }

    // Create autocomplete functionality
    function createAutocomplete() {
        let debounceTimer;

        affiliationsElement.addEventListener('input', function (e) {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(() => {
                handleInput(e.target.value);
            }, 300);
        });

        affiliationsElement.addEventListener('keydown', handleKeydown);
        affiliationsElement.addEventListener('focus', handleFocus);

        // Close autocomplete when clicking outside
        document.addEventListener('click', function (e) {
            if (
                !affiliationsElement.contains(e.target) &&
                !resultsContainer?.contains(e.target)
            ) {
                hideResults();
            }
        });
    }

    function handleInput(term) {
        if (!term || term.length < 2) {
            searchSeq++;
            hideResults();
            return;
        }

        // Check cache first
        if (cache.has(term)) {
            searchSeq++;
            displayResults(cache.get(term));
            return;
        }

        searchAffiliations(term);
    }

    function handleKeydown(e) {
        if (!resultsContainer || currentResults.length === 0) return;

        switch (e.key) {
            case 'ArrowDown':
                e.preventDefault();
                activeIndex = Math.min(
                    activeIndex + 1,
                    currentResults.length - 1
                );
                updateActiveItem();
                break;
            case 'ArrowUp':
                e.preventDefault();
                activeIndex = Math.max(activeIndex - 1, -1);
                updateActiveItem();
                break;
            case 'Enter':
                e.preventDefault();
                if (activeIndex >= 0) {
                    selectItem(currentResults[activeIndex]);
                }
                break;
            case 'Escape':
                hideResults();
                break;
        }
    }

    function handleFocus() {
        if (affiliationsElement.value) {
            handleInput(affiliationsElement.value);
        }
    }

    function searchAffiliations(term) {
        const seq = ++searchSeq;
        const url = `https://api.ror.org/v2/organizations?query=${encodeURIComponent(term)}`;

        fetch(url)
            .then(response => {
                if (!response.ok) {
                    throw new Error(`HTTP error! status: ${response.status}`);
                }
                return response.json();
            })
            .then(rorResponse => {
                if (seq !== searchSeq) {
                    return;
                }
                const availableAffiliations = [];

                if (rorResponse.items) {
                    rorResponse.items.forEach(item => {
                        let additionalInfo = '';
                        const names = item.names || [];

                        const acronymEntry = names.find(
                            n => n.types && n.types.includes('acronym')
                        );
                        if (acronymEntry) {
                            additionalInfo = `[${acronymEntry.value}]`;
                            if (!cacheAcronym.includes(additionalInfo)) {
                                cacheAcronym.push(additionalInfo);
                            }
                        }

                        let displayName = '';
                        const rorDisplayName = names.find(
                            n => n.types && n.types.includes('ror_display')
                        );
                        const labelName = names.find(
                            n => n.types && n.types.includes('label')
                        );

                        if (rorDisplayName) {
                            displayName = rorDisplayName.value;
                        } else if (labelName) {
                            displayName = labelName.value;
                        } else if (names.length > 0) {
                            displayName = names[0].value;
                        }

                        const label =
                            `${displayName} ${additionalInfo} #${item.id}`.trim();
                        availableAffiliations.push({
                            label: label,
                            identifier: item.id,
                            acronym: additionalInfo,
                        });
                    });

                    cache.set(term, availableAffiliations);
                    displayResults(availableAffiliations);
                }
            })
            .catch(error => {
                console.error('Error fetching affiliations:', error);
                if (seq !== searchSeq) {
                    return;
                }
                hideResults();
                announceStatus(
                    translate('Erreur lors de la recherche des affiliations.')
                );
            });
    }

    function displayResults(results) {
        currentResults = results;
        activeIndex = -1;
        affiliationsElement.removeAttribute('aria-activedescendant');

        if (!resultsContainer) {
            createResultsContainer();
        }

        if (results.length === 0) {
            hideResults();
            announceStatus(translate('Aucune affiliation trouvée.'));
            return;
        }

        resultsContainer.replaceChildren();

        results.forEach((result, index) => {
            const item = document.createElement('div');
            item.className = 'autocomplete-item';
            item.id = `affiliations-option-${index}`;
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', 'false');
            item.textContent = result.label;
            item.addEventListener('click', () => selectItem(result));
            item.addEventListener('mouseenter', () => {
                activeIndex = index;
                updateActiveItem();
            });
            resultsContainer.appendChild(item);
        });

        showResults();
        announceStatus(
            `${results.length} ${translate('affiliation(s) disponible(s).')}`
        );
    }

    function createResultsContainer() {
        resultsContainer = document.createElement('div');
        resultsContainer.id = LISTBOX_ID;
        resultsContainer.className = 'autocomplete-results';
        resultsContainer.setAttribute('role', 'listbox');
        resultsContainer.setAttribute(
            'aria-label',
            translate("Suggestions d'affiliations")
        );
        resultsContainer.style.cssText = `
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            z-index: 1000;
            background: white;
            border: 1px solid #ccc;
            border-top: none;
            max-height: 200px;
            overflow-y: auto;
            width: 100%;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        `;

        // Add CSS for items
        const style = document.createElement('style');
        style.textContent = `
            .autocomplete-results .autocomplete-item {
                padding: 8px 12px;
                cursor: pointer;
                border-bottom: 1px solid #eee;
            }
            .autocomplete-results .autocomplete-item:hover,
            .autocomplete-results .autocomplete-item.active {
                background-color: #f0f0f0;
            }
            .autocomplete-results .autocomplete-item:last-child {
                border-bottom: none;
            }
        `;
        document.head.appendChild(style);

        affiliationsElement.parentNode.style.position = 'relative';
        affiliationsElement.parentNode.appendChild(resultsContainer);
    }

    function showResults() {
        if (resultsContainer) {
            resultsContainer.style.display = 'block';
        }
        affiliationsElement.setAttribute('aria-expanded', 'true');
    }

    function hideResults() {
        if (resultsContainer) {
            resultsContainer.style.display = 'none';
        }
        affiliationsElement.setAttribute('aria-expanded', 'false');
        affiliationsElement.removeAttribute('aria-activedescendant');
        currentResults = [];
        activeIndex = -1;
    }

    function updateActiveItem() {
        if (!resultsContainer) return;

        const items = resultsContainer.querySelectorAll('.autocomplete-item');
        items.forEach((item, index) => {
            const isActive = index === activeIndex;
            item.classList.toggle('active', isActive);
            item.setAttribute('aria-selected', isActive ? 'true' : 'false');
            if (isActive && item.id) {
                affiliationsElement.setAttribute(
                    'aria-activedescendant',
                    item.id
                );
            }
        });

        if (activeIndex < 0) {
            affiliationsElement.removeAttribute('aria-activedescendant');
        }
    }

    function selectItem(item) {
        affiliationsElement.value = item.label;
        hideResults();

        // Trigger change event for any listeners
        const changeEvent = new Event('change', { bubbles: true });
        affiliationsElement.dispatchEvent(changeEvent);
    }

    // Handle Add button click
    function handleAddButton() {
        const addButton = document.querySelector(
            'button[data-original-title="Add"]'
        );
        if (addButton) {
            addButton.addEventListener('click', function (e) {
                const affiliationAcronymInput =
                    document.getElementById('affiliationAcronym');
                if (affiliationAcronymInput) {
                    let strAcronym = '';
                    const numberOfAcronyms = cacheAcronym.length;

                    if (
                        flagAddPreviousAffiliationWithNew !== 1 &&
                        affiliationAcronymInput.value !== ''
                    ) {
                        strAcronym += affiliationAcronymInput.value + '||';
                        flagAddPreviousAffiliationWithNew = 1;
                    }

                    cacheAcronym.forEach((acronym, index) => {
                        strAcronym += acronym;
                        if (index < numberOfAcronyms - 1) {
                            strAcronym += '||';
                        }
                    });

                    affiliationAcronymInput.value = strAcronym;
                }
            });
        }
    }

    // Initialize
    initComboboxAria();
    createAutocomplete();
    handleAddButton();

    // Export functions for testing
    window.AffiliationsAutocomplete = {
        searchAffiliations,
        displayResults,
        selectItem,
        cache,
        cacheAcronym,
        currentResults,
    };
}

// Make the function globally available
window.initializeAffiliationsAutocomplete = initializeAffiliationsAutocomplete;

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { initializeAffiliationsAutocomplete };
}

// Initialize on DOM ready for pages that have the form initially
document.addEventListener(
    'DOMContentLoaded',
    initializeAffiliationsAutocomplete
);

// Also initialize immediately if DOM is already loaded
if (document.readyState === 'loading') {
    document.addEventListener(
        'DOMContentLoaded',
        initializeAffiliationsAutocomplete
    );
} else {
    initializeAffiliationsAutocomplete();
}
