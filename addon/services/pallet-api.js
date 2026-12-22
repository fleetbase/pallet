import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';

const NAMESPACE = 'pallet/int/v1';

/**
 * Pallet's server, for the screens that read and act on it without a record in the store: plain JSON in and out,
 * and one way to read what a refusal said. It also tells open screens when something they show has changed.
 */
export default class PalletApiService extends Service {
    @service fetch;

    #listeners = new Map();

    /** The ids a list last showed, by topic: what J and K step through in a document. */
    @tracked trail = {};

    get(path, query = {}) {
        return this.fetch.get(path, this.clean(query), { namespace: NAMESPACE });
    }

    post(path, data = {}) {
        return this.fetch.post(path, data, { namespace: NAMESPACE });
    }

    put(path, data = {}) {
        return this.fetch.put(path, data, { namespace: NAMESPACE });
    }

    patch(path, data = {}) {
        return this.fetch.patch(path, data, { namespace: NAMESPACE });
    }

    delete(path, data = {}) {
        return this.fetch.delete(path, data, { namespace: NAMESPACE });
    }

    /** The same calls on another extension's server, for the screens it adds here: `api.within('shop/int/v1').get(…)`. */
    within(namespace) {
        const call =
            (verb) =>
            (path, data = {}) =>
                this.fetch[verb](path, verb === 'get' ? this.clean(data) : data, { namespace });
        return { get: call('get'), post: call('post'), put: call('put'), patch: call('patch'), delete: call('delete') };
    }

    /** Sends a file as it is (an import, a photo), not as JSON. */
    upload(path, file, fields = {}) {
        const form = new FormData();
        form.append('file', file);
        Object.entries(fields).forEach(([key, value]) => form.append(key, value));

        const headers = { ...this.fetch.getHeaders() };
        // The browser writes the multipart boundary itself.
        delete headers['Content-Type'];

        return fetch(`${this.fetch.host}/${NAMESPACE}/${path}`, { method: 'POST', body: form, headers }).then(async (response) => {
            const body = await response.json().catch(() => ({}));
            if (!response.ok) {
                throw Object.assign(new Error(this.message(body)), { payload: body, status: response.status });
            }
            return body;
        });
    }

    /** Uploads a file to the company's storage and ties it to a record. Gives the stored file. */
    async attach(file, { subject, type, path }) {
        const form = new FormData();
        Object.entries({ file, path: `uploads/${path}`, subject_uuid: subject.uuid, subject_type: subject.type, type, file_size: file.size }).forEach(([key, value]) =>
            form.append(key, value)
        );
        const headers = { ...this.fetch.getHeaders() };
        delete headers['Content-Type'];

        const response = await fetch(`${this.fetch.host}/${this.fetch.namespace}/files/upload`, { method: 'POST', body: form, headers, credentials: 'include' });
        const body = await response.json().catch(() => ({}));
        if (!response.ok) {
            throw Object.assign(new Error(this.message(body)), { payload: body, status: response.status });
        }
        return body.file;
    }

    /** Downloads a file the server makes. Resolves once the browser has it; a refusal rejects with what it said. */
    async download(path, data = {}, { method = 'GET', fileName = 'download' } = {}) {
        const isGet = method === 'GET';
        const query = isGet ? new URLSearchParams(this.clean(data)).toString() : '';
        const response = await fetch(`${this.fetch.host}/${NAMESPACE}/${path}${query ? `?${query}` : ''}`, {
            method,
            headers: this.fetch.getHeaders(),
            body: isGet ? undefined : JSON.stringify(data),
        });
        if (!response.ok) {
            const payload = await response.json().catch(() => ({}));
            throw Object.assign(new Error(this.message(payload)), { payload, status: response.status });
        }

        const named = /filename="?([^";]+)"?/.exec(response.headers.get('Content-Disposition') ?? '')?.[1];
        const link = document.createElement('a');
        link.href = URL.createObjectURL(await response.blob());
        link.download = named ?? fileName;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        return true;
    }

    /** Drops what is not set, so a query never carries `category=undefined`; lists become `ids[]=…`. */
    clean(query) {
        const entries = [];
        for (const [key, value] of Object.entries(query ?? {})) {
            if (value === null || value === undefined || value === '') {
                continue;
            }

            if (Array.isArray(value)) {
                if (value.length) {
                    entries.push([key, value.join(',')]);
                }
                continue;
            }

            entries.push([key, value]);
        }
        return Object.fromEntries(entries);
    }

    /** What a refusal said, in a sentence that can go on the screen. */
    message(error, fallback = 'That did not work. Try again in a moment.') {
        const source = error?.payload ?? error;
        const first = Array.isArray(source?.errors) ? source.errors[0] : source?.errors && typeof source.errors === 'object' ? Object.values(source.errors).flat()[0] : null;
        const text = first?.detail ?? first?.message ?? first ?? source?.error ?? source?.message;
        return typeof text === 'string' && text ? text : fallback;
    }

    /** Calls `fn` whenever something under `topic` (`products`, `stock`…) changed. Returns what stops it. */
    on(topic, fn) {
        const listeners = this.#listeners.get(topic) ?? new Set();
        listeners.add(fn);
        this.#listeners.set(topic, listeners);
        return () => listeners.delete(fn);
    }

    /** Tells every screen that shows one of these topics to read again. */
    changed(...topics) {
        const called = new Set();
        topics.forEach((topic) =>
            [...(this.#listeners.get(topic) ?? [])].forEach((fn) => {
                if (!called.has(fn)) {
                    called.add(fn);
                    fn(topic);
                }
            })
        );
    }
}
