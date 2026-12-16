/*
 * The thread of the questions works without this controller: every answer is a form posted to the server, which
 * redirects to the question being asked, and "change" is a link to the same page with the question reopened. The
 * controller only moves the focus to the question the address points at, and into the free answer when it opens.
 */
class CatalogAssistantSeriesThread extends Controller {
    static targets = ['current', 'revising'];

    connect() {
        this.element.dataset.threadReady = '1';

        if (this.hasCurrentTarget && '#series-current-question' === window.location.hash) {
            this.currentTarget.focus();
        }

        if (this.hasRevisingTarget && '#series-revising-question' === window.location.hash) {
            this.revisingTarget.focus();
        }
    }

    opened(event) {
        const details = event.currentTarget;

        if (details.open) {
            details.querySelector('input:not([type="hidden"]), select')?.focus();
        }
    }
}
