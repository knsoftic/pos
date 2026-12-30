{{--
    Tick-boxes + a bulk action bar, for any list (products, admin businesses).

    The markup is the list's own; this only wires it up:
      [data-bulk-item]          one checkbox per row, value = the row's id
      [data-bulk-page]          the header checkbox: tick / untick this page
      [data-bulk-bar]           hidden until something is ticked
      [data-bulk-count]         "3" / "2,595"
      [data-bulk-all]           "Select all N matching" (only when the page is full)
      [data-bulk-clear]         untick everything
      form[data-bulk-form]      every form that acts on the selection; the
                                ticked ids are copied into it as ids[] (and
                                all_matching=1 when "all N" was chosen)
      [data-bulk-toggle="#id"]  shows / hides a panel (the Edit form)
      data-bulk-confirm="Delete :count products?"   on a bulk form: its confirm
                                question, with :count filled in

    ⚠️ PLAIN JAVASCRIPT, NOT ALPINE, ON PURPOSE. Alpine ships inside Livewire
    here, and on the live site Livewire's asset once 404'd (see confirm-dialog).
    A bulk bar that silently never appears is survivable; one that appears but
    sends no ids would make "Delete" a button that deletes nothing — or, worse,
    a stale list. So the ids are written into each form the moment a box
    changes, never at submit time: the confirm dialog re-submits the form
    itself, and a submit-time hook would not run on that second submit.
--}}
@once
    @push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const bar = document.querySelector('[data-bulk-bar]');

            if (! bar) {
                return;
            }

            const total = parseInt(bar.dataset.bulkTotal || '0', 10);
            const items = () => Array.from(document.querySelectorAll('[data-bulk-item]'));
            const pageBox = document.querySelector('[data-bulk-page]');
            const allLink = bar.querySelector('[data-bulk-all]');
            const forms = Array.from(document.querySelectorAll('form[data-bulk-form]'));
            let allMatching = false;

            const fmt = (n) => n.toLocaleString('en-US');

            const sync = () => {
                const ticked = items().filter((box) => box.checked);
                const count = allMatching ? total : ticked.length;
                const pageFull = ticked.length > 0 && ticked.length === items().length;

                bar.classList.toggle('hidden', count === 0);
                bar.querySelectorAll('[data-bulk-count]').forEach((el) => { el.textContent = fmt(count); });

                if (pageBox) {
                    pageBox.checked = pageFull;
                    pageBox.indeterminate = ticked.length > 0 && ! pageFull;
                }

                // Offer "all N" only when this page is all ticked and there is more.
                if (allLink) {
                    allLink.classList.toggle('hidden', allMatching || ! pageFull || total <= ticked.length);
                }

                forms.forEach((form) => {
                    form.querySelectorAll('input[data-bulk-generated]').forEach((el) => el.remove());

                    const add = (name, value) => {
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = name;
                        input.value = value;
                        input.dataset.bulkGenerated = '1';
                        form.appendChild(input);
                    };

                    if (allMatching) {
                        add('all_matching', '1');
                    } else {
                        ticked.forEach((box) => add('ids[]', box.value));
                    }

                    if (form.dataset.bulkConfirm) {
                        form.dataset.confirm = form.dataset.bulkConfirm.replace(':count', fmt(count));
                    }

                    // A form that was confirmed once and then not sent must ask again.
                    delete form.dataset.confirmed;
                });
            };

            document.addEventListener('change', (event) => {
                if (event.target.matches('[data-bulk-item]')) {
                    allMatching = false;
                    sync();
                } else if (event.target.matches('[data-bulk-page]')) {
                    allMatching = false;
                    items().forEach((box) => { box.checked = event.target.checked; });
                    sync();
                }
            });

            allLink?.addEventListener('click', () => {
                allMatching = true;
                items().forEach((box) => { box.checked = true; });
                sync();
            });

            bar.querySelectorAll('[data-bulk-clear]').forEach((button) => button.addEventListener('click', () => {
                allMatching = false;
                items().forEach((box) => { box.checked = false; });
                sync();
            }));

            document.querySelectorAll('[data-bulk-toggle]').forEach((button) => button.addEventListener('click', () => {
                document.querySelector(button.dataset.bulkToggle)?.classList.toggle('hidden');
            }));

            // Back-button / reload can restore ticks the browser remembered.
            sync();
        });
    </script>
    @endpush
@endonce
