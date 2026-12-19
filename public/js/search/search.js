document.addEventListener('DOMContentLoaded', function () {
    // Facet filters (vanilla JS, replaces jquery.fastLiveFilter.js).
    // The matching list is found by field name (id "<field>-facet-input" ->
    // class "<field>-facet-list") rather than by DOM position, as the input is not
    // the <ul>'s immediate sibling (a <div class="facet-content"> comes in between).
    document
        .querySelectorAll('input[id$="-facet-input"]')
        .forEach(function (input) {
            var fieldName = input.id.replace(/-facet-input$/, '');
            var list = document.querySelector('.' + fieldName + '-facet-list');
            if (!list) {
                return;
            }
            var items = Array.prototype.slice.call(list.children);
            input.addEventListener('input', function () {
                var filter = input.value.toLowerCase();
                items.forEach(function (item) {
                    item.style.display =
                        item.textContent.toLowerCase().indexOf(filter) >= 0
                            ? ''
                            : 'none';
                });
            });
        });

    // A facet checkbox leads to the search filtered (or no longer filtered) by its value
    document.addEventListener('change', function (event) {
        var item = event.target;
        if (
            item instanceof HTMLInputElement &&
            item.type === 'checkbox' &&
            item.dataset.target
        ) {
            window.location.href = item.dataset.target;
        }
    });

    var query = document.getElementById('q');
    if (query) {
        query.focus();
    }
});
