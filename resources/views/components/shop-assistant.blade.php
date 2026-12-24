{{--
    The floating assistant (#chat).

    ================= WHO SEES THIS =================
    ⚠️ THE BUSINESS OWNER, AND NOBODY ELSE. The controller checks it again —
    hiding a button is presentation, not a permission — but it is checked here
    too so a cashier never sees a door they cannot open.

    ================= WHY BUTTONS AND NOT A TEXT BOX =================
    A text box would promise that anything can be asked, which would need a
    language model: a key, a price per message, and the shop's own figures
    leaving this server for somebody else's. Offering the questions instead
    costs nothing, cannot be misunderstood, and keeps every number at home.

    The questions are written in Roman Urdu because that is what the person
    reading them speaks. The answers come from the same reports the screens
    draw — there is no second definition of "today's sale" anywhere.
--}}
{{-- Not on the till (#9): its Pay button sits at the very bottom of the
     cart, exactly where this button floats, and the till is a place to work,
     not to chat. Every other page has it. --}}
@if (auth()->user()?->isOwner() && ! request()->routeIs('app.pos.*'))
    <div
        x-data="shopAssistant()"
        x-init="init()"
        class="fixed bottom-5 right-5 z-50 print:hidden"
    >
        {{-- ─────────────────────────── the panel ─────────────────────────── --}}
        <div
            x-show="open"
            x-cloak
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0 translate-y-2"
            class="mb-3 flex w-[min(22rem,calc(100vw-2.5rem))] flex-col overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-2xl dark:border-slate-700 dark:bg-slate-900"
            style="max-height: min(32rem, calc(100vh - 7rem))"
        >
            <div class="flex items-center justify-between gap-2 border-b border-slate-100 bg-brand-600 px-4 py-3 dark:border-slate-800">
                <div class="min-w-0">
                    <p class="truncate text-sm font-semibold text-white">Hisaab</p>
                    <p class="truncate text-[11px] text-brand-100">Sawal chunein, jawab foran</p>
                </div>
                <button type="button" @click="open = false" class="rounded-lg p-1 text-brand-100 hover:bg-brand-500 hover:text-white">
                    <x-icon name="x" class="h-4 w-4" />
                </button>
            </div>

            <div class="flex-1 space-y-3 overflow-y-auto p-4" x-ref="log">
                <template x-for="(message, i) in messages" :key="i">
                    <div>
                        <div
                            :class="message.from === 'bot'
                                ? 'bg-slate-100 text-slate-800 dark:bg-slate-800 dark:text-slate-100'
                                : 'bg-brand-600 text-white ml-auto'"
                            class="w-fit max-w-[90%] whitespace-pre-line rounded-2xl px-3 py-2 text-sm leading-relaxed"
                            x-html="message.html"
                        ></div>

                        <template x-if="message.report">
                            <a :href="message.report"
                               class="mt-1.5 inline-flex items-center gap-1 text-xs font-medium text-brand-600 hover:underline dark:text-brand-400">
                                Poori report kholein →
                            </a>
                        </template>
                    </div>
                </template>

                <template x-if="busy">
                    <p class="text-xs text-slate-400">Dekh raha hoon…</p>
                </template>
            </div>

            {{-- ⚠️ The questions, not a text box. See the note at the top. --}}
            <div class="border-t border-slate-100 p-3 dark:border-slate-800">
                <div class="flex flex-wrap gap-1.5">
                    <template x-for="q in questions" :key="q.id">
                        <button type="button" @click="ask(q)" :disabled="busy"
                                class="rounded-full border border-slate-200 px-3 py-1.5 text-xs text-slate-700 transition hover:border-brand-300 hover:bg-brand-50 disabled:opacity-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800"
                                x-text="q.label"></button>
                    </template>
                </div>
            </div>
        </div>

        {{-- ─────────────────────────── the button ────────────────────────── --}}
        <button
            type="button"
            @click="toggle()"
            class="ml-auto flex h-14 w-14 items-center justify-center rounded-full bg-brand-600 text-white shadow-xl transition hover:bg-brand-700"
            :aria-label="open ? 'Band karein' : 'Hisaab poochein'"
        >
            <x-icon name="mail" class="h-6 w-6" x-show="! open" />
            <x-icon name="x" class="h-6 w-6" x-show="open" x-cloak />
        </button>
    </div>

    @push('scripts')
    <script>
        function shopAssistant() {
            return {
                open: false,
                started: false,
                busy: false,
                messages: [],
                questions: [],

                init() {
                    // Nothing is fetched until the button is pressed: most of
                    // the day nobody opens this, and the till must stay fast.
                },

                async toggle() {
                    this.open = ! this.open;

                    if (this.open && ! this.started) {
                        this.started = true;
                        await this.greet();
                    }
                },

                async greet() {
                    this.busy = true;

                    try {
                        const res = await fetch(@js(route('app.assistant.open')), {
                            headers: { Accept: 'application/json' },
                        });
                        const data = await res.json();

                        this.questions = data.questions || [];
                        this.push('bot', data.text);
                    } catch (e) {
                        this.push('bot', 'Abhi jawab nahi mil raha. Thori der baad dekhein.');
                    } finally {
                        this.busy = false;
                    }
                },

                async ask(question) {
                    if (this.busy) return;

                    this.push('me', question.label);
                    this.busy = true;

                    try {
                        const res = await fetch(@js(route('app.assistant.ask')), {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                Accept: 'application/json',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            },
                            body: JSON.stringify({ id: question.id }),
                        });

                        const data = await res.json();

                        if (! res.ok) {
                            this.push('bot', 'Ye main nahi dekh sakta.');
                            return;
                        }

                        this.questions = data.questions || this.questions;
                        this.push('bot', data.text, this.reportUrl(data));
                    } catch (e) {
                        this.push('bot', 'Jawab nahi mil saka. Internet dekh lein.');
                    } finally {
                        this.busy = false;
                    }
                },

                reportUrl(data) {
                    if (! data.report) return null;

                    const url = new URL(
                        @js(url('/app/reports')) + '/' + data.report,
                        window.location.origin,
                    );

                    Object.entries(data.filters || {}).forEach(([k, v]) => url.searchParams.set(k, v));

                    return url.toString();
                },

                push(from, text, report = null) {
                    /*
                     | ⚠️ Escaped first, THEN **bold** turned into markup.
                     |
                     | These strings carry product and customer names, which a
                     | shop types itself. Dropping them into x-html unescaped
                     | would make a product called <img onerror=…> run in the
                     | owner's own session — the one session that can see
                     | everything.
                     */
                    const safe = String(text)
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;')
                        .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');

                    this.messages.push({ from, html: safe, report });

                    this.$nextTick(() => {
                        const log = this.$refs.log;
                        if (log) log.scrollTop = log.scrollHeight;
                    });
                },
            };
        }
    </script>
    @endpush
@endif
