<x-layouts.app title="My profile">

    <x-flash />

    <div class="mx-auto max-w-3xl space-y-5">

        {{-- ─────────────────────────── your details ─────────────────────────── --}}
        <form method="POST" action="{{ route('app.profile.update') }}" class="card p-5">
            @csrf
            @method('PUT')

            <h3 class="font-semibold text-slate-900 dark:text-white">Your details</h3>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">How your name shows on receipts, sales and the activity log.</p>

            <div class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
                <div>
                    <label for="name" class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-300">Full name</label>
                    <input id="name" name="name" type="text" required maxlength="120"
                           value="{{ old('name', $user->name) }}" class="input" />
                    @error('name') <p class="mt-1 text-sm text-rose-600">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="phone" class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-300">
                        Phone <span class="text-slate-400">(optional)</span>
                    </label>
                    <input id="phone" name="phone" type="text" maxlength="40"
                           value="{{ old('phone', $user->phone) }}" class="input" />
                    @error('phone') <p class="mt-1 text-sm text-rose-600">{{ $message }}</p> @enderror
                </div>

                <div class="md:col-span-2">
                    <label for="email" class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-300">Email (your login)</label>
                    <input id="email" type="email" value="{{ $user->email }}" class="input bg-slate-50 text-slate-500 dark:bg-slate-800/50" readonly />
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                        @if ($user->isOwner())
                            To change the owner's email, contact KN Softic.
                        @else
                            Your manager or the shop owner can change this under Employees.
                        @endif
                    </p>
                </div>
            </div>

            <div class="mt-5 flex justify-end">
                <button type="submit" class="btn-primary">Save details</button>
            </div>
        </form>

        {{-- ─────────────────────────── your password ────────────────────────── --}}
        <form method="POST" action="{{ route('app.profile.password') }}" class="card p-5">
            @csrf
            @method('PUT')

            <h3 class="font-semibold text-slate-900 dark:text-white">Change password</h3>
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">
                Type your current password first. Other browsers that were remembering you will be signed out.
            </p>

            <div class="mt-4 grid grid-cols-1 gap-4 md:grid-cols-2">
                <div class="md:col-span-2 md:max-w-sm">
                    <label for="current_password" class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-300">Current password</label>
                    <input id="current_password" name="current_password" type="password" required autocomplete="current-password" class="input" />
                    @error('current_password', 'password') <p class="mt-1 text-sm text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="password" class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-300">New password</label>
                    <input id="password" name="password" type="password" required autocomplete="new-password" class="input" />
                    <x-password-hint class="mt-1" />
                    @error('password', 'password') <p class="mt-1 text-sm text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="password_confirmation" class="mb-1.5 block text-sm font-medium text-slate-700 dark:text-slate-300">Confirm new password</label>
                    <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password" class="input" />
                </div>
            </div>

            <div class="mt-5 flex justify-end">
                <button type="submit" class="btn-primary">Change password</button>
            </div>
        </form>

    </div>

</x-layouts.app>
