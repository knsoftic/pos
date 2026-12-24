/*
 | The till's own queue, for sales rung up with no connection.
 | #pos.offline_mode
 |
 | ============================ WHY INDEXEDDB AND NOT localStorage ============================
 | localStorage is synchronous, capped at a few megabytes, and — the part that
 | matters — a string store with no transactions. Two tabs of the same till
 | writing at once would silently lose one of them. IndexedDB gives real
 | transactions and enough room for a day's selling.
 |
 | ⚠️ THE HONEST LIMIT OF ALL OF THIS, stated here because the code cannot fix
 | it and the UI has to say it out loud:
 |
 |     A QUEUED SALE EXISTS IN ONE BROWSER ON ONE MACHINE.
 |
 | No backup reaches it, because it never reached the server. The machine
 | dying, its storage being cleared, or somebody opening the till in a private
 | window takes that money with it. That is why the banner is loud and
 | permanent, why syncing is attempted the moment anything returns, and why
 | `pos.offline` is marked sensitive.
 */

const DB_NAME = 'kn-pos-offline';
const DB_VERSION = 1;
const STORE = 'queued-sales';

function open() {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open(DB_NAME, DB_VERSION);

        request.onupgradeneeded = () => {
            const db = request.result;

            if (! db.objectStoreNames.contains(STORE)) {
                // Keyed by the idempotency key: the same sale cannot be
                // queued twice, however many times a shaky button is pressed.
                db.createObjectStore(STORE, { keyPath: 'idempotency_key' });
            }
        };

        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

function tx(mode, run) {
    return open().then((db) => new Promise((resolve, reject) => {
        const transaction = db.transaction(STORE, mode);
        const store = transaction.objectStore(STORE);
        const result = run(store);

        transaction.oncomplete = () => resolve(result && result.result !== undefined ? result.result : result);
        transaction.onerror = () => reject(transaction.error);
    }));
}

export const queue = {
    /** Put a finished sale in the queue. */
    add(sale) {
        return tx('readwrite', (store) => store.put(sale));
    },

    /** Everything still waiting, oldest first — the order they were rung up. */
    all() {
        return tx('readonly', (store) => store.getAll()).then(
            (rows) => (rows || []).sort((a, b) => String(a.sold_at).localeCompare(String(b.sold_at))),
        );
    },

    count() {
        return tx('readonly', (store) => store.count());
    },

    /** Drop the ones the server has confirmed it holds. */
    forget(keys) {
        return tx('readwrite', (store) => {
            keys.forEach((key) => store.delete(key));
        });
    },

    /**
     * The next invoice number for this till.
     *
     * ⚠️ FROM A RESERVED SERIES, because the ordinary number is COUNT(*) + 1
     * over a table this machine cannot reach. The counter code keeps it apart
     * from other tills; the running number keeps it apart from itself. The
     * server checks both before accepting it — see SaleService.
     */
    nextInvoiceNo(prefix, counterCode) {
        const storageKey = 'kn-pos-offline-seq-' + counterCode;
        const next = (parseInt(localStorage.getItem(storageKey) || '0', 10) || 0) + 1;

        localStorage.setItem(storageKey, String(next));

        return prefix + '-' + counterCode + '-' + next;
    },
};

/**
 * Send everything waiting, and forget what the server confirms.
 *
 * ⚠️ A REFUSED SALE IS KEPT, not dropped. "The product was deleted" needs a
 * person, and throwing the sale away would destroy the only record that the
 * money was taken. It stays in the queue and stays on the banner until
 * somebody deals with it.
 */
export async function flush(url, csrf) {
    const waiting = await queue.all();

    if (waiting.length === 0) {
        return { stored: 0, refused: 0, waiting: 0 };
    }

    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrf,
        },
        // At most 200 at a time: the server caps the batch, and a shop that
        // has been offline for days should not have one request carry it all.
        body: JSON.stringify({ sales: waiting.slice(0, 200) }),
    });

    if (! response.ok) {
        // Could not be delivered. Nothing is forgotten; the banner stays.
        return { stored: 0, refused: 0, waiting: waiting.length, failed: true };
    }

    const data = await response.json();

    const settled = (data.results || [])
        .filter((r) => r.status === 'stored' || r.status === 'already')
        .map((r) => r.key);

    await queue.forget(settled);

    return {
        stored: data.stored || 0,
        refused: data.refused || 0,
        waiting: await queue.count(),
    };
}
