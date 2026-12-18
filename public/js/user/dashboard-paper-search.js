/**
 * Dashboard Paper Search Module
 * Handles paper search functionality with improved error handling and user feedback
 */
class DashboardPaperSearch {
    constructor(container) {
        this.container = container;
        this.identifier = container.querySelector(
            '[data-role="paper-identifier"]'
        );
        this.submitBtn = container.querySelector('[data-role="submit-btn"]');
        this.suffix = container.dataset.suffix || '';
        this.from = container.dataset.from || '';

        if (!this.identifier || !this.submitBtn) {
            console.error(
                'Dashboard paper search: Required elements not found in container',
                container
            );
            return;
        }

        // Note: when this component sits inside a collapsible .panel-heading, the collapse
        // toggle in public/js/functions.js ignores clicks originating here, so there is no
        // need to stop propagation (which would also break document-level handlers).

        this.init();
    }

    init() {
        this.submitBtn.addEventListener('click', e => {
            e.preventDefault();
            this.goToArticle();
        });

        this.identifier.addEventListener('keyup', e => {
            if (e.key === 'Enter' || e.keyCode === 13) {
                this.goToArticle();
            }
        });
    }

    goToArticle() {
        const idValue = this.identifier.value.trim();

        if (!idValue) {
            message(
                translate("Veuillez indiquer l'identifiant du document."),
                'error'
            );
            return;
        }

        if (isNaN(idValue) || idValue <= 0) {
            message(
                translate(
                    "La valeur saisie n'est pas correcte, l'identifiant doit être un nombre positif."
                ),
                'error'
            );
            return;
        }

        this.setLoadingState(true);

        const formData = new FormData();
        formData.append('id', idValue);
        formData.append('from', this.from);

        fetch('/paper/ajaxgetlastpaperid', {
            method: 'POST',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: formData,
        })
            .then(response => {
                if (!response.ok && response.status !== 404) {
                    throw new Error(
                        'Network response was not ok: ' + response.status
                    );
                }
                return response.text();
            })
            .then(response => {
                try {
                    const jsonParsed = JSON.parse(response);
                    const lastDocid = parseInt(jsonParsed.docid);

                    if (jsonParsed.exception) {
                        console.error(
                            'Server exception:',
                            jsonParsed.exception
                        );
                        message(
                            translate(
                                "Une erreur interne s'est produite, veuillez recommencer."
                            ),
                            'error'
                        );
                        return;
                    }

                    if (lastDocid && lastDocid > 0) {
                        window.location.href =
                            '/' +
                            jsonParsed.controller +
                            '/view?id=' +
                            lastDocid;
                    } else if (jsonParsed.error) {
                        message(jsonParsed.error, 'error');
                    } else {
                        // No explicit error but docid is 0 - paper doesn't exist
                        message(
                            translate("L'article avec l'identifiant : ") +
                                idValue +
                                translate(
                                    " n'existe pas ou n'est pas accessible."
                                ),
                            'error'
                        );
                    }
                } catch (parseError) {
                    console.error(
                        'JSON parse error:',
                        parseError,
                        'Response:',
                        response
                    );
                    message(
                        translate(
                            'Erreur lors du traitement de la réponse du serveur.'
                        ),
                        'error'
                    );
                }
            })
            .catch(error => {
                console.error('Fetch error:', error);
                message(
                    translate(
                        'Erreur de connexion. Veuillez vérifier votre connexion réseau et réessayer.'
                    ),
                    'error'
                );
            })
            .finally(() => {
                this.setLoadingState(false);
            });
    }

    setLoadingState(isLoading) {
        if (isLoading) {
            this.submitBtn.disabled = true;
            this.originalBtnContent = this.submitBtn.innerHTML;
            this.submitBtn.innerHTML =
                '<span class="glyphicon glyphicon-refresh glyphicon-spin"></span>';
        } else {
            this.submitBtn.disabled = false;
            this.submitBtn.innerHTML = this.originalBtnContent;
        }
    }
}

// Initialize all dashboard paper search components when DOM is ready
document.addEventListener('DOMContentLoaded', function () {
    const searchContainers = document.querySelectorAll(
        '[data-component="dashboard-paper-search"]'
    );
    searchContainers.forEach(container => {
        new DashboardPaperSearch(container);
    });
});
