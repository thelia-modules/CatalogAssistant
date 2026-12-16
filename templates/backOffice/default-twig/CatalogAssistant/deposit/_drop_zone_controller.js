// Included as it is in the script of _drop_zone.html.twig, which imports Controller and registers the class.
const ACCEPTED_EXTENSIONS = ['csv', 'tsv', 'txt', 'xlsx'];
const SPREADSHEET_EXTENSIONS = ['xlsx'];

/**
 * The files of a deposit, dropped or chosen all at once: each one is checked in the browser (type, size, twin in the
 * selection, ceilings of the deposit), shown as a card, then the accepted ones are sent in packets the server takes.
 * The first packet makes the deposit (the form of the page), the next ones join it. The server stays the judge: what
 * it refuses is shown as it says it. Without this controller the form is an ordinary multipart form.
 */
class CatalogAssistantDropZone extends Controller {
    static targets = ['input', 'zone', 'list', 'summary', 'progress', 'status', 'alert', 'legacy', 'submit', 'label'];

    static values = {
        limits: Object,
        messages: Object,
        existingCount: Number,
        existingBytes: Number,
        showUrl: String,
    };

    connect() {
        this.entries = [];
        this.sending = false;
        this.addUrl = null;
        this.createdShowUrl = null;
        this.sentNames = [];
        this.counter = 0;

        this.inputTarget.hidden = true;
        this.inputTarget.required = false;
        this.zoneTarget.hidden = false;
        this.legacyTargets.forEach((element) => {
            element.hidden = true;
        });

        if (this.hasLabelTarget) {
            this.zoneTarget.setAttribute('aria-labelledby', `${this.labelTarget.id} ${this.zoneTarget.id}-text`);
        }

        // A file dropped beside the zone would be opened by the browser and the page lost with the selection.
        this.keepPage = (event) => {
            if (this.carriesFiles(event)) {
                event.preventDefault();
            }
        };
        window.addEventListener('dragover', this.keepPage);
        window.addEventListener('drop', this.keepPage);

        this.element.dataset.dropZoneReady = '1';
        this.render();
    }

    disconnect() {
        window.removeEventListener('dragover', this.keepPage);
        window.removeEventListener('drop', this.keepPage);
    }

    choose() {
        if (!this.sending) {
            this.inputTarget.click();
        }
    }

    picked() {
        this.add(Array.from(this.inputTarget.files ?? []));
        this.inputTarget.value = '';
    }

    over(event) {
        if (this.sending || !this.carriesFiles(event)) {
            return;
        }

        event.preventDefault();
        this.zoneTarget.classList.add('ca-over');
    }

    leave() {
        this.zoneTarget.classList.remove('ca-over');
    }

    drop(event) {
        event.preventDefault();
        this.zoneTarget.classList.remove('ca-over');

        if (!this.sending) {
            this.add(Array.from(event.dataTransfer?.files ?? []));
        }
    }

    remove(event) {
        if (this.sending) {
            return;
        }

        const id = Number(event.params.id);
        this.entries = this.entries.filter((entry) => entry.id !== id);
        this.render();
    }

    submit(event) {
        event.preventDefault();

        if (this.sending) {
            return;
        }

        if (0 === this.accepted().length) {
            this.showAlert(this.messages.nothingToSend);

            return;
        }

        this.run();
    }

    add(files) {
        this.alertTarget.replaceChildren();
        files.forEach((file) => {
            this.counter += 1;
            this.entries.push({ id: this.counter, file, reason: null });
        });
        this.render();
    }

    get messages() {
        return this.messagesValue;
    }

    get limits() {
        return this.limitsValue;
    }

    carriesFiles(event) {
        return Array.from(event.dataTransfer?.types ?? []).includes('Files');
    }

    extensionOf(name) {
        const dot = name.lastIndexOf('.');

        return dot < 0 ? '' : name.slice(dot + 1).toLowerCase();
    }

    /**
     * What each file is, in the order of the selection: the first of two twins stays, the files that no longer fit in
     * the deposit are the last ones.
     */
    evaluate() {
        const seen = new Set();
        let count = this.existingCountValue;
        let bytes = this.existingBytesValue;

        this.entries.forEach((entry) => {
            const key = `${entry.file.name}|${entry.file.size}`;
            entry.reason = null;

            if (!ACCEPTED_EXTENSIONS.includes(this.extensionOf(entry.file.name))) {
                entry.reason = this.messages.reasonType;
            } else if (entry.file.size > this.limits.maxFileBytes) {
                entry.reason = this.format(this.messages.reasonTooLarge, { '%limit%': this.size(this.limits.maxFileBytes, 2) });
            } else if (seen.has(key)) {
                entry.reason = this.messages.reasonDuplicate;
            } else if (count + 1 > this.limits.maxFiles) {
                entry.reason = this.format(this.messages.reasonDepositFull, { '%max%': this.limits.maxFiles });
            } else if (bytes + entry.file.size > this.limits.maxDepositBytes) {
                entry.reason = this.format(this.messages.reasonDepositTooBig, { '%limit%': this.size(this.limits.maxDepositBytes) });
            } else {
                seen.add(key);
                count += 1;
                bytes += entry.file.size;
            }
        });
    }

    accepted() {
        return this.entries.filter((entry) => null === entry.reason);
    }

    refused() {
        return this.entries.filter((entry) => null !== entry.reason);
    }

    render() {
        this.evaluate();

        this.listTarget.replaceChildren(...this.entries.map((entry) => this.card(entry)));

        const accepted = this.accepted();
        const acceptedBytes = accepted.reduce((total, entry) => total + entry.file.size, 0);
        const room = {
            '%files%': Math.max(0, this.limits.maxFiles - this.existingCountValue - accepted.length),
            '%space%': this.size(Math.max(0, this.limits.maxDepositBytes - this.existingBytesValue - acceptedBytes)),
        };
        const lines = [
            0 === this.entries.length
                ? this.format(this.messages.summaryEmpty, room)
                : this.format(this.messages.summary, { '%count%': accepted.length, '%size%': this.size(acceptedBytes), ...room }),
        ];

        if (this.refused().length > 0) {
            lines.push(this.format(this.messages.refusedNote, { '%count%': this.refused().length }));
        }

        this.summaryTarget.textContent = lines.join(' ');
        this.submitTarget.disabled = this.sending || 0 === accepted.length;
        this.zoneTarget.disabled = this.sending;
    }

    card(entry) {
        const refused = null !== entry.reason;
        const spreadsheet = SPREADSHEET_EXTENSIONS.includes(this.extensionOf(entry.file.name));
        const icon = refused ? 'bi-file-earmark-x' : spreadsheet ? 'bi-file-earmark-spreadsheet' : 'bi-file-earmark-text';

        const item = document.createElement('li');
        item.className = 'col-12 col-md-6 col-xl-4';
        item.dataset.testid = 'catalog-assistant-drop-card';
        item.dataset.status = refused ? 'refused' : 'accepted';

        const card = document.createElement('div');
        card.className = `card h-100 ${refused ? 'border-danger' : ''}`;

        const body = document.createElement('div');
        body.className = 'card-body d-flex align-items-start gap-2 p-2';

        const glyph = document.createElement('i');
        glyph.className = `bi ${icon} fs-3 ${refused ? 'text-danger' : 'text-primary'}`;
        glyph.setAttribute('aria-hidden', 'true');

        const text = document.createElement('div');
        text.className = 'flex-grow-1 min-w-0';

        const name = document.createElement('div');
        name.className = 'fw-semibold small text-break';
        name.dataset.testid = 'catalog-assistant-drop-card-name';
        name.textContent = entry.file.name;

        const size = document.createElement('div');
        size.className = 'small text-muted';
        size.textContent = this.size(entry.file.size);

        text.append(name, size);

        if (refused) {
            const reason = document.createElement('div');
            reason.className = 'small text-danger';
            reason.dataset.testid = 'catalog-assistant-drop-card-reason';
            reason.textContent = entry.reason;
            text.append(reason);
        }

        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn btn-sm btn-outline-secondary';
        remove.dataset.testid = 'catalog-assistant-drop-card-remove';
        remove.dataset.action = 'click->catalog-assistant-drop-zone#remove';
        remove.dataset.catalogAssistantDropZoneIdParam = String(entry.id);
        remove.disabled = this.sending;
        remove.setAttribute('aria-label', this.format(this.messages.removeNamed, { '%name%': entry.file.name }));
        remove.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i>';

        body.append(glyph, text, remove);
        card.append(body);
        item.append(card);

        return item;
    }

    /**
     * Packets of at most the number of files and the weight the server takes in one request; a file is never cut.
     */
    packets(entries) {
        const packets = [];
        let current = [];
        let weight = 0;

        entries.forEach((entry) => {
            if (current.length > 0 && (current.length >= this.limits.maxFilesPerSend || weight + entry.file.size > this.limits.maxBytesPerSend)) {
                packets.push(current);
                current = [];
                weight = 0;
            }

            current.push(entry);
            weight += entry.file.size;
        });

        if (current.length > 0) {
            packets.push(current);
        }

        return packets;
    }

    async run() {
        const form = new FormData(this.element);
        form.delete('files[]');
        const token = form.get('_token');
        const packets = this.packets(this.accepted());
        const rows = packets.map((packet, index) => this.progressRow(packet, index, packets.length));
        const created = null === this.addUrl;
        let added = 0;
        let ignored = 0;

        this.sending = true;
        this.alertTarget.replaceChildren();
        this.progressTarget.replaceChildren(...rows.map((row) => row.element));
        this.render();

        for (let index = 0; index < packets.length; index += 1) {
            const packet = packets[index];
            const body = new FormData();

            if (null === this.addUrl) {
                form.forEach((value, key) => body.append(key, value));
            } else {
                body.append('_token', token);
            }

            packet.forEach((entry) => body.append('files[]', entry.file, entry.file.name));

            if (index === packets.length - 1) {
                body.append('last', '1');
                body.append('added', String(added));
                body.append('ignored', String(ignored));

                if (created) {
                    body.append('created', '1');
                }
            }

            this.statusTarget.textContent = this.format(this.messages.sending, { '%current%': index + 1, '%total%': packets.length });

            let answer;

            try {
                answer = await this.post(null === this.addUrl ? this.element.action : this.addUrl, body, (ratio) => rows[index].set(ratio));
            } catch (failure) {
                this.stop(index, packets, failure.message);

                return;
            }

            if (true !== answer.ok) {
                this.stop(index, packets, answer.message ?? this.messages.unexpected.replace('%status%', '?'));

                return;
            }

            rows[index].set(1);
            added += answer.added;
            ignored += answer.ignored;
            this.addUrl = answer.addUrl;
            this.createdShowUrl = answer.showUrl;
            this.sentNames.push(...packet.map((entry) => entry.file.name));
            const sent = new Set(packet.map((entry) => entry.id));
            this.entries = this.entries.filter((entry) => !sent.has(entry.id));
        }

        this.statusTarget.textContent = this.messages.done;
        window.location.assign(this.createdShowUrl ?? this.showUrlValue);
    }

    stop(index, packets, reason) {
        this.sending = false;
        this.statusTarget.textContent = '';

        const unsent = packets.slice(index).flat().map((entry) => entry.file.name);
        const alert = document.createElement('div');
        alert.className = 'alert alert-danger mb-0';
        alert.dataset.testid = 'catalog-assistant-drop-failure';

        const title = document.createElement('p');
        title.className = 'fw-semibold mb-1';
        title.textContent = this.format(this.messages.failed, { '%current%': index + 1, '%total%': packets.length, '%reason%': reason });
        alert.append(title);

        if (this.sentNames.length > 0) {
            alert.append(this.names(this.format(this.messages.sentList, { '%count%': this.sentNames.length }), this.sentNames, 'catalog-assistant-drop-failure-sent'));
        }

        alert.append(this.names(this.format(this.messages.unsentList, { '%count%': unsent.length }), unsent, 'catalog-assistant-drop-failure-unsent'));

        const target = this.createdShowUrl;

        if (null !== target) {
            const hint = document.createElement('p');
            hint.className = 'mb-0 mt-2';
            hint.append(`${this.messages.completeFromPage} `);

            const link = document.createElement('a');
            link.className = 'alert-link';
            link.href = target;
            link.dataset.testid = 'catalog-assistant-drop-failure-open';
            link.textContent = this.messages.openDeposit;
            hint.append(link);
            alert.append(hint);
        } else {
            const hint = document.createElement('p');
            hint.className = 'mb-0 mt-2';
            hint.textContent = this.messages.retryHint;
            alert.append(hint);
        }

        this.alertTarget.replaceChildren(alert);
        this.render();
    }

    names(title, names, testid) {
        const block = document.createElement('div');
        block.className = 'small';
        block.dataset.testid = testid;

        const heading = document.createElement('div');
        heading.textContent = title;

        const list = document.createElement('div');
        list.className = 'text-break';
        list.textContent = names.join(', ');

        block.append(heading, list);

        return block;
    }

    progressRow(packet, index, total) {
        const bytes = packet.reduce((sum, entry) => sum + entry.file.size, 0);
        const label = this.format(this.messages.packetTitle, { '%current%': index + 1, '%total%': total, '%count%': packet.length, '%size%': this.size(bytes) });

        const element = document.createElement('div');
        element.dataset.testid = 'catalog-assistant-drop-packet';

        const caption = document.createElement('div');
        caption.className = 'small';
        caption.textContent = label;

        const track = document.createElement('div');
        track.className = 'progress';
        track.setAttribute('role', 'progressbar');
        track.setAttribute('aria-label', label);
        track.setAttribute('aria-valuemin', '0');
        track.setAttribute('aria-valuemax', '100');
        track.setAttribute('aria-valuenow', '0');

        const bar = document.createElement('div');
        bar.className = 'progress-bar';
        bar.style.width = '0%';
        track.append(bar);
        element.append(caption, track);

        return {
            element,
            set: (ratio) => {
                const percent = Math.round(Math.min(1, Math.max(0, ratio)) * 100);
                bar.style.width = `${percent}%`;
                track.setAttribute('aria-valuenow', String(percent));
                element.dataset.percent = String(percent);
            },
        };
    }

    post(url, body, progress) {
        return new Promise((resolve, reject) => {
            const request = new XMLHttpRequest();
            request.open('POST', url);
            request.setRequestHeader('Accept', 'application/json');
            request.upload.addEventListener('progress', (event) => {
                if (event.lengthComputable) {
                    progress(event.loaded / event.total);
                }
            });
            request.addEventListener('load', () => {
                try {
                    const answer = JSON.parse(request.responseText);

                    if (null !== answer && 'object' === typeof answer && 'boolean' === typeof answer.ok) {
                        resolve(answer);

                        return;
                    }
                } catch (ignored) {
                    // not an answer of the component: said below
                }

                reject(new Error(this.format(this.messages.unexpected, { '%status%': request.status })));
            });
            request.addEventListener('error', () => reject(new Error(this.messages.network)));
            request.addEventListener('abort', () => reject(new Error(this.messages.network)));
            request.send(body);
        });
    }

    showAlert(message) {
        const alert = document.createElement('div');
        alert.className = 'alert alert-warning mb-0';
        alert.textContent = message;
        this.alertTarget.replaceChildren(alert);
    }

    size(bytes, precision = 1) {
        const units = this.messages.units;
        let value = bytes;
        let unit = 0;

        while (value >= 1024 && unit < units.length - 1) {
            value /= 1024;
            unit += 1;
        }

        const digits = 0 === unit || Number.isInteger(value) ? 0 : precision;

        return `${new Intl.NumberFormat(document.documentElement.lang || undefined, { maximumFractionDigits: digits }).format(value)} ${units[unit]}`;
    }

    format(template, values) {
        return Object.entries(values).reduce((text, [key, value]) => text.split(key).join(String(value)), template);
    }
}
