<?php
// Halaman pemain: saldo, daftar pertanyaan, pasang tebakan, taruhan saya.
// Data awal disisipkan langsung di halaman; setelah itu disegarkan lewat api.php.
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/bet_lib.php';
require_once __DIR__ . '/layout.php';

$me    = require_login();
$state = player_state($me);

render_header('Beranda');
?>
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<script>
window.INITIAL_STATE = <?= json_encode($state, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;

function playerApp() {
    return {
        ...window.INITIAL_STATE,
        tab: 'questions',
        clockOffset: 0,         // selisih jam server - jam HP (detik)
        tick: Date.now(),       // dipakai supaya countdown ter-update tiap detik
        modal: null,            // {question, option_id}
        amount: '',
        sending: false,
        error: '',
        toast: '',

        init() {
            this.clockOffset = this.server_ts - Math.floor(Date.now() / 1000);
            setInterval(() => this.tick = Date.now(), 1000);
            setInterval(() => this.refresh(), 30000);
            document.addEventListener('visibilitychange', () => { if (!document.hidden) this.refresh(); });
        },

        nowServer() { return Math.floor(this.tick / 1000) + this.clockOffset; },
        isOpen(q) { return q.phase === 'open' && q.closes_ts > this.nowServer(); },
        get openQuestions() { return this.questions.filter(q => this.isOpen(q)); },
        get otherQuestions() { return this.questions.filter(q => !this.isOpen(q)); },

        pts(n) { return Number(n).toLocaleString('id-ID'); },
        signed(n) { return (n > 0 ? '+' : '') + this.pts(n); },
        // Estimasi multiplier = total_pool / stake_opsi (masih bisa berubah sampai ditutup)
        multiplier(q, o) {
            if (!o.stake) return '–';
            return '×' + (q.total_pool / o.stake).toLocaleString('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
        },
        get myRank() { const r = this.leaderboard.find(x => x.id === this.me.id); return r ? r.rank : null; },
        countdown(q) {
            let s = Math.max(0, q.closes_ts - this.nowServer());
            const d = Math.floor(s / 86400); s %= 86400;
            const h = Math.floor(s / 3600);  s %= 3600;
            const m = Math.floor(s / 60);    s %= 60;
            return (d ? d + 'h ' : '') + (d || h ? h + 'j ' : '') + m + 'm ' + s + 'd';
        },
        phaseLabel(q) {
            if (this.isOpen(q)) return ['Dibuka', 'bg-emerald-100 text-emerald-800'];
            return {
                open:    ['Menunggu hasil', 'bg-amber-100 text-amber-800'],
                waiting: ['Menunggu hasil', 'bg-amber-100 text-amber-800'],
                settled: ['Selesai', 'bg-sky-100 text-sky-800'],
                void:    ['Dibatalkan', 'bg-red-100 text-red-700'],
            }[q.phase];
        },
        betLabel(b) {
            return {
                menunggu:     ['Menunggu', 'bg-slate-100 text-slate-700'],
                menang:       ['Menang +' + this.pts(b.payout), 'bg-emerald-100 text-emerald-800'],
                kalah:        ['Kalah', 'bg-red-100 text-red-700'],
                dikembalikan: ['Dikembalikan', 'bg-sky-100 text-sky-800'],
            }[b.status];
        },

        apply(data) {
            for (const k of ['me', 'balance', 'server_ts', 'questions', 'bets', 'leaderboard', 'history']) this[k] = data[k];
            this.clockOffset = this.server_ts - Math.floor(Date.now() / 1000);
        },
        async refresh() {
            try {
                const res = await fetch('api.php?action=state', { headers: { 'Accept': 'application/json' } });
                if (res.status === 401) { location.href = 'login.php'; return; }
                if (res.ok) this.apply(await res.json());
            } catch (e) { /* jaringan putus sesaat: coba lagi di putaran berikutnya */ }
        },

        openModal(q, option_id = null) {
            this.modal = { question: q, option_id: option_id ?? (q.options.length ? q.options[0].id : null) };
            this.amount = this.balance >= q.min_bet ? String(q.min_bet) : '';
            this.error = '';
        },
        get amountNum() { return /^\d+$/.test(this.amount) ? parseInt(this.amount, 10) : 0; },
        get canSubmit() {
            return this.modal && !this.sending && this.modal.option_id &&
                   this.amountNum >= this.modal.question.min_bet && this.amountNum <= this.balance;
        },
        async submitBet() {
            if (!this.canSubmit) return;
            this.sending = true;
            this.error = '';
            try {
                const res = await fetch('api.php?action=bet', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-Token': document.querySelector('meta[name=csrf-token]').content,
                    },
                    body: JSON.stringify({
                        question_id: this.modal.question.id,
                        option_id: this.modal.option_id,
                        amount: this.amountNum,
                    }),
                });
                if (res.status === 401) { location.href = 'login.php'; return; }
                const data = await res.json();
                if (!data.ok) { this.error = data.error; await this.refresh(); return; }
                this.apply(data);
                this.modal = null;
                this.showToast(data.message);
            } catch (e) {
                this.error = 'Koneksi bermasalah. Cek "Taruhan saya" sebelum mencoba lagi.';
            } finally {
                this.sending = false;
            }
        },
        showToast(msg) { this.toast = msg; setTimeout(() => this.toast = '', 3000); },
    };
}
</script>

<div x-data="playerApp()" class="max-w-md mx-auto px-4 pb-24">
    <!-- Header + saldo -->
    <header class="pt-5 pb-3 flex items-center justify-between">
        <div>
            <div class="text-xs text-slate-500">Halo,</div>
            <h1 class="text-lg font-bold" x-text="me.name"><?= e($me['name']) ?></h1>
        </div>
        <div class="flex items-center gap-3">
            <?php if ($me['is_admin']): ?>
                <a href="admin.php" class="text-sm rounded-lg bg-slate-800 text-white px-3 py-1.5">Panel Admin</a>
            <?php endif; ?>
            <form method="post" action="logout.php">
                <?= csrf_field() ?>
                <button class="text-sm text-slate-600 underline">Keluar</button>
            </form>
        </div>
    </header>

    <section class="bg-gradient-to-br from-emerald-600 to-emerald-700 text-white rounded-2xl shadow p-5">
        <div class="text-sm opacity-90">Saldo kamu</div>
        <div class="text-3xl font-bold tabular-nums" data-testid="balance">
            <span x-text="pts(balance)"><?= fmt_points($state['balance']) ?></span> poin
        </div>
        <div class="text-xs opacity-80 mt-1">
            <span x-show="myRank">Peringkat <strong x-text="'#' + myRank"></strong> dari <span x-text="leaderboard.length"></span> · </span>Poin virtual gratis, bukan uang asli.
        </div>
    </section>

    <nav class="grid grid-cols-4 gap-1 bg-white rounded-xl p-1 shadow mt-4 sticky top-2 z-10">
        <template x-for="[key, label] in [['questions', 'Pertanyaan'], ['bets', 'Taruhan'], ['rank', 'Peringkat'], ['history', 'Riwayat']]" :key="key">
            <button @click="tab = key" :class="tab === key ? 'bg-slate-800 text-white' : 'text-slate-600'"
                    class="py-2 rounded-lg text-xs sm:text-sm font-semibold" x-text="label"></button>
        </template>
    </nav>

    <!-- ===================== Tab Pertanyaan -->
    <div x-show="tab === 'questions'" class="space-y-4 mt-4">
        <p x-show="openQuestions.length === 0" class="text-center text-sm text-slate-500 py-6">
            Belum ada pertanyaan yang bisa ditebak.
        </p>

        <template x-for="q in openQuestions" :key="q.id">
            <article class="bg-white rounded-2xl shadow p-4 space-y-3">
                <div class="flex justify-between gap-2">
                    <h2 class="font-semibold" x-text="q.title"></h2>
                    <span class="shrink-0 h-fit text-xs rounded-full px-2 py-1" :class="phaseLabel(q)[1]" x-text="phaseLabel(q)[0]"></span>
                </div>
                <div class="text-xs text-slate-500 flex flex-wrap gap-x-3">
                    <span>⏳ Tutup dalam <strong class="text-slate-700 tabular-nums" x-text="countdown(q)"></strong></span>
                    <span>Pool <strong class="text-slate-700" x-text="pts(q.total_pool)"></strong></span>
                    <span x-show="q.type === 'multi'" class="text-violet-700">Bisa lebih dari 1 jawaban benar</span>
                </div>
                <ul class="space-y-2">
                    <template x-for="o in q.options" :key="o.id">
                        <li>
                            <button @click="openModal(q, o.id)"
                                    class="w-full flex justify-between items-center rounded-xl border border-slate-200 px-3 py-3 text-left active:bg-slate-50">
                                <span>
                                    <span class="font-medium" x-text="o.label"></span>
                                    <span x-show="o.my_stake > 0" class="block text-xs text-emerald-700">
                                        Tebakanmu: <span x-text="pts(o.my_stake)"></span>
                                    </span>
                                </span>
                                <span class="text-right shrink-0">
                                    <span class="block font-semibold text-emerald-700 tabular-nums" x-text="multiplier(q, o)" data-testid="mult"></span>
                                    <span class="block text-xs text-slate-500 tabular-nums" x-text="pts(o.stake) + ' poin'"></span>
                                </span>
                            </button>
                        </li>
                    </template>
                </ul>
                <div class="text-xs text-slate-400">
                    ×multiplier = perkiraan bayaran per 1 poin, masih bisa berubah sampai pertanyaan ditutup.<br>
                    Min. <span x-text="pts(q.min_bet)"></span> poin · tutup <span x-text="q.closes_at"></span> WIB
                </div>
            </article>
        </template>

        <template x-if="otherQuestions.length">
            <h3 class="text-sm font-semibold text-slate-500 pt-2">Sudah ditutup</h3>
        </template>
        <template x-for="q in otherQuestions" :key="'o' + q.id">
            <article class="bg-white/70 rounded-2xl shadow-sm p-4 space-y-2">
                <div class="flex justify-between gap-2">
                    <h2 class="font-semibold text-slate-700" x-text="q.title"></h2>
                    <span class="shrink-0 h-fit text-xs rounded-full px-2 py-1" :class="phaseLabel(q)[1]" x-text="phaseLabel(q)[0]"></span>
                </div>
                <div class="text-xs text-slate-500">Pool <span x-text="pts(q.total_pool)"></span> poin</div>
                <ul class="text-sm space-y-1">
                    <template x-for="o in q.options" :key="o.id">
                        <li class="flex justify-between rounded px-2 py-1"
                            :class="q.phase === 'settled' && o.is_winner ? 'bg-emerald-50 font-semibold text-emerald-800' : 'bg-slate-50'">
                            <span><span x-show="q.phase === 'settled' && o.is_winner">✓ </span><span x-text="o.label"></span>
                                <span x-show="o.my_stake > 0" class="text-xs text-slate-500">(tebakanmu <span x-text="pts(o.my_stake)"></span>)</span></span>
                            <span class="tabular-nums text-slate-500" x-text="pts(o.stake)"></span>
                        </li>
                    </template>
                </ul>
            </article>
        </template>
    </div>

    <!-- ===================== Tab Taruhan saya -->
    <div x-show="tab === 'bets'" x-cloak class="space-y-2 mt-4">
        <p x-show="bets.length === 0" class="text-center text-sm text-slate-500 py-6">Kamu belum memasang tebakan.</p>
        <template x-for="b in bets" :key="b.id">
            <div class="bg-white rounded-xl shadow p-3">
                <div class="flex justify-between gap-2">
                    <div class="text-sm font-medium" x-text="b.question_title"></div>
                    <span class="shrink-0 h-fit text-xs rounded-full px-2 py-1" :class="betLabel(b)[1]" x-text="betLabel(b)[0]"></span>
                </div>
                <div class="text-sm mt-1"><span x-text="b.option_label"></span> · <strong x-text="pts(b.amount)"></strong> poin</div>
                <div class="text-xs text-slate-400" x-text="b.created_at"></div>
            </div>
        </template>
    </div>

    <!-- ===================== Tab Peringkat -->
    <div x-show="tab === 'rank'" x-cloak class="mt-4">
        <div class="bg-white rounded-2xl shadow divide-y">
            <template x-for="r in leaderboard" :key="r.id">
                <div class="flex items-center gap-3 px-4 py-3" :class="r.id === me.id ? 'bg-emerald-50' : ''">
                    <span class="w-8 text-center font-bold tabular-nums"
                          :class="r.rank <= 3 ? 'text-amber-600' : 'text-slate-400'"
                          x-text="r.rank <= 3 ? ['🥇', '🥈', '🥉'][r.rank - 1] : r.rank"></span>
                    <span class="flex-1 font-medium" x-text="r.name + (r.id === me.id ? ' (kamu)' : '')"></span>
                    <span class="tabular-nums font-semibold" x-text="pts(r.balance)"></span>
                </div>
            </template>
            <p x-show="leaderboard.length === 0" class="p-4 text-sm text-slate-500 text-center">Belum ada pemain.</p>
        </div>
        <p class="text-xs text-slate-500 text-center mt-2">Berdasarkan saldo saat ini. Poin yang sedang dipasang belum dihitung sampai hasil keluar.</p>
    </div>

    <!-- ===================== Tab Riwayat poin -->
    <div x-show="tab === 'history'" x-cloak class="mt-4 space-y-2">
        <p x-show="history.length === 0" class="text-center text-sm text-slate-500 py-6">Belum ada riwayat.</p>
        <template x-for="t in history" :key="t.id">
            <div class="bg-white rounded-xl shadow p-3 flex justify-between gap-3">
                <div class="min-w-0">
                    <div class="text-sm font-medium" x-text="t.type_label"></div>
                    <div x-show="t.desc && t.desc !== t.type_label" class="text-xs text-slate-500 break-words" x-text="t.desc"></div>
                    <div class="text-xs text-slate-400" x-text="t.created_at"></div>
                </div>
                <div class="text-right shrink-0">
                    <div class="font-semibold tabular-nums" :class="t.amount > 0 ? 'text-emerald-700' : 'text-red-600'" x-text="signed(t.amount)"></div>
                    <div class="text-xs text-slate-400 tabular-nums">saldo <span x-text="pts(t.balance)"></span></div>
                </div>
            </div>
        </template>
    </div>

    <!-- ===================== Modal pasang tebakan -->
    <div x-show="modal" x-cloak class="fixed inset-0 z-20 bg-black/40 flex items-end sm:items-center justify-center"
         @click.self="if (!sending) modal = null" @keydown.escape.window="if (!sending) modal = null">
        <template x-if="modal">
            <form @submit.prevent="submitBet()" class="bg-white w-full max-w-md rounded-t-2xl sm:rounded-2xl p-5 space-y-4">
                <div class="flex justify-between gap-2">
                    <h2 class="font-semibold" x-text="modal?.question.title"></h2>
                    <button type="button" @click="modal = null" :disabled="sending" class="text-slate-400 text-xl leading-none">×</button>
                </div>

                <fieldset class="space-y-2">
                    <legend class="text-sm font-medium mb-1">Pilihanmu</legend>
                    <template x-for="o in (modal?.question.options ?? [])" :key="o.id">
                        <label class="flex items-center gap-3 rounded-xl border px-3 py-2"
                               :class="modal?.option_id === o.id ? 'border-emerald-500 bg-emerald-50' : 'border-slate-200'">
                            <input type="radio" name="option" :value="o.id" :checked="modal?.option_id === o.id"
                                   @change="if (modal) modal.option_id = o.id" class="accent-emerald-600">
                            <span class="flex-1" x-text="o.label"></span>
                        </label>
                    </template>
                </fieldset>

                <div>
                    <label class="text-sm font-medium" for="amount">Nominal (poin)</label>
                    <input id="amount" x-model="amount" @input="amount = amount.replace(/\D/g, '')" inputmode="numeric" autocomplete="off"
                           class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-3 text-lg tabular-nums">
                    <div class="grid grid-cols-4 gap-2 mt-2">
                        <template x-for="v in [5000, 10000, 25000]" :key="v">
                            <button type="button" @click="amount = String(v)" :disabled="v > balance"
                                    class="rounded-lg bg-slate-100 py-2 text-sm font-semibold disabled:opacity-40"
                                    x-text="(v / 1000) + 'rb'"></button>
                        </template>
                        <button type="button" @click="amount = String(balance)" :disabled="balance <= 0"
                                class="rounded-lg bg-slate-100 py-2 text-sm font-semibold disabled:opacity-40">Semua</button>
                    </div>
                    <p class="text-xs text-slate-500 mt-2">
                        Saldo <span x-text="pts(balance)"></span> · min. <span x-text="pts(modal?.question.min_bet ?? 0)"></span> poin
                    </p>
                    <p x-show="amountNum > balance" class="text-xs text-red-600 mt-1">Nominal melebihi saldo.</p>
                    <p x-show="modal && amount !== '' && amountNum < modal.question.min_bet" class="text-xs text-red-600 mt-1">Di bawah minimal tebakan.</p>
                </div>

                <p x-show="error" x-text="error" class="text-sm bg-red-50 text-red-700 rounded-lg p-3" role="alert"></p>

                <button type="submit" :disabled="!canSubmit"
                        class="w-full rounded-lg bg-emerald-600 text-white font-semibold py-3 disabled:opacity-40">
                    <span x-show="!sending">Pasang <span x-text="amountNum ? pts(amountNum) + ' poin' : ''"></span></span>
                    <span x-show="sending">Memproses…</span>
                </button>
                <p class="text-xs text-slate-400 text-center">Tebakan yang sudah dipasang tidak bisa dibatalkan.</p>
            </form>
        </template>
    </div>

    <!-- Toast -->
    <div x-show="toast" x-cloak x-transition class="fixed bottom-6 inset-x-0 flex justify-center z-30">
        <div class="bg-slate-900 text-white text-sm rounded-full px-4 py-2 shadow" x-text="toast"></div>
    </div>
</div>
<?php
render_footer();
