{
const root = document.getElementById('how-app');
const RISKS = [
  {id: 'edit', step: 'verify', ask: 'What if someone edits an old entry?', answer: 'The check finds it, even when the new amounts still add up.', limit: 'Run the check on a schedule. It finds the change, it doesn’t prevent it.', test: ['Feature/VerifierTest.php', 'finds an amount changed behind the model, even when it still balances']},
  {id: 'forge', step: 'close', ask: 'What if they rewrite the history to match?', answer: 'A signed close gives them away. They’d need your secret key, which never has to be in the database.', limit: 'This covers closed periods, with a signing key set. Keep a copy on a disk that can’t be overwritten too.', test: ['Feature/SigningAndAnchorTest.php', 'finds heads rewritten to match a forged close record']},
  {id: 'delete', step: 'verify', ask: 'What if someone deletes a transaction?', answer: 'It leaves a gap in the numbering and breaks the seal after it. The check reports both.', limit: 'Cutting off the newest entries and covering the tracks only shows once their period has closed.', test: ['Feature/VerifierTest.php', 'finds a transaction deleted behind the model']},
  {id: 'race', step: 'post', ask: 'What if two payments hit one wallet at once?', answer: 'They queue. The second sees what the first left, so the wallet can’t be spent twice.', limit: 'Use MySQL or PostgreSQL for this. The test races separate processes on both.', test: ['Concurrency/LedgerConcurrencyTest.php', 'never takes a wallet below zero when spends race']},
  {id: 'twice', step: 'post', ask: 'What if a payment webhook arrives twice?', answer: 'It’s booked once. The second time, you get the original transaction back.', limit: 'Both must carry the same key, so build it from something stable, like the payment’s id.', test: ['Concurrency/LedgerConcurrencyTest.php', 'posts a repeated key once under concurrency']},
  {id: 'uneven', step: 'post', ask: 'What if the two sides don’t add up?', answer: 'It’s refused, and nothing is written. Half a booking can’t exist.', limit: 'It checks the sums. It can’t tell that you picked the wrong account.', test: ['Feature/LedgerWriterTest.php', 'rejects a posting that breaks a rule and writes nothing']},
  {id: 'mistake', step: 'reverse', ask: 'What if we booked it wrong?', answer: 'Reverse it. The mistake, the correction and the reason all stay on record.', limit: 'You list which types may be reversed. An undo that would overdraw a wallet is refused.', test: ['Feature/ReversalTest.php', 'mirrors a transaction once, with its reason in the audit log']},
  {id: 'late', step: 'close', ask: 'What if someone books into a closed month?', answer: 'It’s refused. A correction goes into the open month, where everyone can see it.', limit: 'A month stays open until it’s closed. You choose the number of grace days.', test: ['Feature/LedgerWriterTest.php', 'refuses postings into a closed period']},
];
const NEEDS = [
  {id: 'wallet', step: 'post', ask: 'Can I keep customer balances or store credit?', answer: 'Yes. Each customer gets an account, created on first use. By default it can’t go below zero.', more: ['Selling AI features? See a call paid from this wallet ↓', 'on']},
  {id: 'market', step: 'post', ask: 'Can I track what I owe my sellers?', answer: 'Yes. One sale can credit the seller, your fee and the tax together, in a single booking.'},
  {id: 'money', step: 'post', ask: 'Can I use more than one currency?', answer: 'Yes. Every account names its currency, and each currency has to add up on its own.'},
  {id: 'history', step: 'read', ask: 'Can I show customers their history?', answer: 'Yes. Read any account’s balance and its entries, newest first, page by page.'},
  {id: 'month', step: 'close', ask: 'Can I close the month?', answer: 'Yes. Or the week, quarter or year. If you don’t need periods, turn them off.'},
  {id: 'auditor', step: 'prove', ask: 'What can I show an auditor?', answer: 'A signed file per closed period. They can check the signature with your public key alone.'},
  {id: 'move', step: 'bring', ask: 'Can I move from my current system?', answer: 'Yes. Bring your opening balances and the keys you already used, so nothing is paid out twice.'},
  {id: 'apart', step: 'post', ask: 'Can I keep separate books?', answer: 'Yes. Name as many ledgers as you need. Each one has its own chain and balances on its own.'},
];
const NODES = {
  feature: [20, -166, 175, 'aiapp', ['AI features', 'chat, search, images'], ['UsageRequest', 'who pays, which model']],
  reply: [20, -92, 175, 'aiapp', ['The answer', 'from your AI provider'], ['TokenUsage', 'tokens in, tokens out']],
  before: [270, -166, 184, 'tracker', ['Before the call', 'asks if it may go ahead'], ['authorize()', 'on the Tracker']],
  after: [270, -92, 184, 'tracker', ['After the call', 'counts what it used'], ['settle()', 'or void() if it failed']],
  hold: [526, -166, 430, 'billing', ['Holds credit', 'sets the estimated price aside'], ['LedgerGate::authorize()', 'posts ai_hold']],
  charge: [526, -92, 316, 'billing', ['Charges the real price', 'or gives it all back if the call failed'], ['LedgerGate::settle()', 'posts ai_charge, or ai_release on void']],
  sale: [20, 60, 175, 'app', ['Sales', 'orders, fees, payouts'], ['Sale', 'extends Posting']],
  topup: [20, 165, 175, 'app', ['Top-ups', 'credit, gift cards'], ['TopUp', 'extends Posting']],
  undo: [20, 270, 175, 'app', ['Corrections', 'refunds, mistakes'], ['Reversals', 'or ledger:reverse']],
  old: [20, 375, 175, 'app', ['Your old system', 'opening balances'], ['Importer', 'balances and used keys']],
  writer: [270, 60, 440, 'ledger', ['The bookkeeper', 'checks both sides, then writes them together or not at all'], ['LedgerWriter', 'locks, checks and writes in one database transaction']],
  customer: [270, 165, 136, 'ledger', ['Customers', 'what they hold'], ['wallet', 'owned by a model']],
  seller: [422, 165, 136, 'ledger', ['Sellers', 'what you owe'], ['payable', 'owned by a model']],
  revenue: [574, 165, 136, 'ledger', ['Your business', 'what you earned'], ['revenue', 'system account']],
  chain: [270, 270, 440, 'ledger', ['Sealed history', 'each entry locks the one before it'], ['ledger_transactions', 'prev_hash, hash (SHA-256)']],
  verify: [270, 375, 210, 'ledger', ['Full check', 'adds everything up again'], ['ledger:verify', 'hashes, balances, zero sums']],
  close: [500, 375, 210, 'ledger', ['Closed periods', 'weekly to yearly, or none'], ['ledger:close-period', 'checkpoints, signed heads']],
  read: [785, 165, 175, 'out', ['Your screens', 'balances and history'], ['Balances', 'balance(), history()']],
  anchor: [785, 270, 175, 'out', ['A copy elsewhere', 'can’t be overwritten'], ['Anchor disk', 'one JSON file per period']],
  auditor: [785, 375, 175, 'out', ['Your auditor', 'checks the signature'], ['Public key', 'Ed25519 signature']],
};
const EDGES = {
  feature_before: ['M195,-140H270', 'asks', 232, -148, 'middle'],
  reply_after: ['M195,-66H270', 'tokens', 232, -74, 'middle'],
  before_hold: ['M454,-140H526', 'OK?', 490, -148, 'middle'],
  after_charge: ['M454,-66H526', 'used', 490, -74, 'middle'],
  hold_writer: ['M900,-114V-5H750V86H710', 'books', 908, -60],
  charge_writer: ['M620,-40V60', 'books', 628, 0],
  sale_writer: ['M195,86H270', 'books', 232, 78, 'middle'],
  topup_writer: ['M195,191C235,191 232,98 270,98', 'books', 240, 160],
  undo_writer: ['M195,296C246,296 220,106 270,106', 'the opposite', 240, 232],
  old_writer: ['M195,401C258,401 208,110 268,110', 'opening', 236, 330],
  writer_customer: ['M338,112V165', '+ and −', 346, 143],
  writer_seller: ['M490,112V165', '+ and −', 498, 143],
  writer_revenue: ['M642,112V165', '+ and −', 650, 143],
  customer_chain: ['M338,217V270', 'sealed', 346, 248],
  seller_chain: ['M490,217V270', 'sealed', 498, 248],
  revenue_chain: ['M642,217V270', 'sealed', 650, 248],
  chain_verify: ['M375,322V375', 'recheck', 383, 353],
  chain_close: ['M605,322V375', 'at period end', 613, 353],
  revenue_read: ['M710,191H785', 'read', 747, 183, 'middle'],
  close_anchor: ['M710,392C750,392 745,296 785,296', 'copy', 752, 335],
  anchor_auditor: ['M872,322V375', 'signed file', 880, 353],
};
const ACCOUNTS = ['customer', 'seller', 'revenue'];
const STEPS = {
  hold: {name: 'Hold credit', view: 'on', on: ['feature', 'before', 'hold', 'writer', 'customer'], via: ['feature_before', 'before_hold', 'hold_writer', 'writer_customer'], plain: 'A user asks for something that needs AI. Before the call goes out, its estimated price is set aside in their wallet. If the wallet is empty, the call is refused.', code: 'The tracker asks LedgerGate first. It posts ai_hold from wallet to ai.held through this ledger, and refuses with OutOfCredit when the wallet is at zero or below.', run: `$authorization = app(Tracker::class)->authorize($request);`},
  charge: {name: 'Charge the call', view: 'on', on: ['reply', 'after', 'charge', 'writer', 'customer', 'revenue'], via: ['reply_after', 'after_charge', 'charge_writer', 'writer_customer', 'writer_revenue'], plain: 'The answer is in, so the real price is known. That goes to you, and what’s left of the hold goes back to the user’s wallet.', code: 'settle() posts one ai_charge: the whole hold leaves ai.held, the price goes to ai.revenue and the rest to wallet. It’s keyed on the call’s id, so a replay charges nothing more.', run: `$tracker->settle($authorization, new TokenUsage(inputTokens: 80_000, outputTokens: 10_000));`},
  release: {name: 'If the call fails', view: 'on', on: ['reply', 'after', 'charge', 'writer', 'customer'], via: ['reply_after', 'after_charge', 'charge_writer', 'writer_customer'], plain: 'No answer, no charge. The whole hold goes back to the user’s wallet.', code: 'void() posts ai_release from ai.held back to wallet. Tracker::track() wraps a closure and voids the call when it throws.', run: `$reply = $tracker->track($request, fn () => $client->send($prompt));`},
  bring: {name: 'Bring it over', on: ['old', 'writer', ...ACCOUNTS], via: ['old_writer', 'writer_customer', 'writer_seller', 'writer_revenue'], plain: 'Start with the balances you have today, as one opening entry. Payments you already handled won’t be booked again.', code: 'Importer posts the opening lines as one balanced posting and stores the idempotency keys you already used. Their digest is part of the hash.', run: `app(Importer::class)->import('general', 'import:2026-12', fn (Accounts $accounts): array => [
    new Line($accounts->system('opening', 'EUR', allowsNegative: true), -1000),
    new Line($accounts->of($ann, 'wallet', 'EUR'), 1000),
], usedKeys: [['key' => "grant:{$ann->id}", 'type' => 'grant']], reason: 'moved from the old system');`},
  post: {name: 'Book it', on: ['sale', 'topup', 'writer', ...ACCOUNTS], via: ['sale_writer', 'topup_writer', 'writer_customer', 'writer_seller', 'writer_revenue'], plain: 'Money moves: a sale, a top-up, a payout. It’s written on both sides at once. If they don’t add up to zero, nothing is saved.', code: 'A posting is a class with a ledger, a type, an idempotency key and its lines. LedgerWriter locks the ledger head and the accounts, checks the lines and writes. A repeated key returns the original transaction.', run: `public function lines(Accounts $accounts): array
{
    return [
        new Line($accounts->of($this->buyer, 'wallet', 'EUR'), -10_000),
        new Line($accounts->of($this->seller, 'payable', 'EUR'), 9_000),
        new Line($accounts->system('revenue', 'EUR'), 1_000),
    ];
}`},
  reverse: {name: 'Undo', on: ['undo', 'writer', ...ACCOUNTS], via: ['undo_writer', 'writer_customer', 'writer_seller', 'writer_revenue'], plain: 'Nothing is erased. An undo is a new entry with the opposite amounts, so anyone can see the mistake, the fix and the reason.', code: 'The models throw on update and delete. A reversal mirrors every line, links to the original and is posted once. List the types that may be reversed in ledger.reversible_types.', run: `php artisan ledger:reverse {transaction-id} --reason="booked twice" --actor={admin-id}`},
  read: {name: 'Read balances', on: [...ACCOUNTS, 'read'], via: ['revenue_read'], plain: 'Show a customer their balance and every entry behind it.', code: 'Balances reads by ledger, code, currency and owner, and never creates an account. history() is paginated, newest first, each entry with its transaction.', run: `$balances->balance('general', 'wallet', 'EUR', $user);
$balances->history('general', 'wallet', 'EUR', $user, perPage: 25);`},
  seal: {name: 'Seal', on: [...ACCOUNTS, 'chain'], via: ['customer_chain', 'seller_chain', 'revenue_chain'], plain: 'Each entry carries a fingerprint of the one before it. Change an old one and the seals stop matching.', code: 'Each transaction stores prev_hash and a SHA-256 hash over its own fields and lines. Every ledger has its own chain.', run: `$transaction->prev_hash;
$transaction->hash;`},
  verify: {name: 'Check the books', on: ['chain', 'verify'], via: ['chain_verify'], plain: 'One command adds everything up again and checks every seal. If someone changed an entry or a balance by hand, it says so.', code: 'Recomputes every hash, balance, zero sum and closed period, from the first transaction or from the last close. It fails when anything differs.', run: `Schedule::command('ledger:verify')->dailyAt('01:00');`},
  close: {name: 'Close a period', on: ['chain', 'close', 'anchor'], via: ['chain_close', 'close_anchor'], plain: 'At the end of the month, the books are checked and closed. Nothing can be added to it after that. You can sign the result and keep a copy somewhere else.', code: 'ledger:close-period runs the verifier, stores a checkpoint per account and the head of every chain, signs them with Ed25519 when a key is set, and writes them to the anchor disk.', run: `Schedule::command('ledger:close-period')->dailyAt('02:00')->withoutOverlapping();`},
  prove: {name: 'Prove it', on: ['close', 'anchor', 'auditor'], via: ['close_anchor', 'anchor_auditor'], plain: 'Hand over the signed file. Your auditor can check who signed it without access to your system.', code: 'The anchored JSON holds the heads, signature and key id. SignedHead::messageFor() rebuilds the signed message, and libsodium checks it.', run: `sodium_crypto_sign_verify_detached(
    base64_decode($head['signature']), $message, base64_decode($head['public_key']),
);`},
};
const PKG = 'ledger';
const VIEWS = {off: ['Just the ledger', '0 0 980 455'], on: ['Add AI calls', '0 -218 980 673', 'hold']};
const START = 'off';
const ZONES = [['aiapp', 8, 199, 'Your app', -208, 180], ['tracker', 254, 216, 'laravel-ai-cost-tracker', -208, 180], ['billing', 510, 462, 'laravel-ai-billing', -208, 180], ['app', 8, 199, 'Your app', 10, 433], ['ledger', 254, 472, 'laravel-double-entry-ledger', 10, 433], ['out', 773, 199, 'What comes out', 10, 433]];
const ONLY = {aiapp: 'on', tracker: 'on', billing: 'on'};
const OFFER = {view: 'on', title: 'Let the wallet pay for AI', text: 'AI billing adds this to your ledger. Composer brings the cost tracker along. <a href="https://ikidnapmyself.github.io/laravel-ai-cost-tracker/">Only want to see costs?</a>'};

// Everything below is the same in docs/how.js of all three packages.
const REPO = {ledger: 'laravel-double-entry-ledger', tracker: 'laravel-ai-cost-tracker', billing: 'laravel-ai-billing'};
const flow = () => Object.keys(STEPS).filter(id => (STEPS[id].view ?? state.view) === state.view);
const SETS = {risks: RISKS, needs: NEEDS};
const esc = text => String(text).replace(/[&<>"]/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;'}[c]));

document.head.append(Object.assign(document.createElement('style'), {textContent: `
.how[data-side=billing],.how [data-side=billing]{--c:light-dark(#a3203f,#ff8fa8);--on:light-dark(#fff,#1a070b)}.how[data-side=tracker],.how [data-side=tracker]{--c:light-dark(#1f47c4,#8aa6ff);--on:light-dark(#fff,#0b1020)}
.how[data-view=off] .v-on,.how[data-view=on] .v-off{display:none}.how .get.offer{margin:18px 0 0}.how [data-owner=gap] rect{stroke-dasharray:6 5}.how .get.offer p a{color:inherit;font-weight:600}
.how .steps2 [hidden]{display:none}
.how .stage{position:relative}.how .explore{display:none}
.how.idle .top,.how.idle .steps2,.how.idle .say,.how.idle .offer{display:none}
.how.idle .explore{display:flex;position:absolute;inset:1px;align-items:flex-end;justify-content:center;padding:0 16px 28px;border:0;border-radius:13px;background:linear-gradient(transparent 45%,color-mix(in srgb,var(--bg) 88%,transparent) 88%);cursor:pointer}
.how .explore span{padding:13px 30px;border-radius:999px;background:var(--c);color:var(--on);font-size:18px;font-weight:600;box-shadow:0 6px 24px rgba(0,0,0,.28)}
.how .explore:hover span{filter:brightness(1.12)}.how .explore:focus-visible{outline-offset:-6px}
.how .also{border:0;background:none;padding:0;min-height:0;text-align:left;font-size:16px;text-decoration:underline;text-underline-offset:3px;display:inline-block;margin-top:10px;color:inherit;font-weight:600}.how .also[hidden]{display:none}
.how{text-align:left}.how[data-side=ledger],.how [data-side=ledger]{--c:light-dark(#0b5d63,#62b6bc);--on:light-dark(#fff,#101014)}
.how [data-side=out]{--c:light-dark(#5a6068,#a9b0ba);--on:light-dark(#fff,#101014)}
.how .asks{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:22px}
.how .asks button{display:flex;flex-direction:column;justify-content:space-between;gap:14px;text-align:left;font-size:16px;line-height:1.35;font-weight:600;padding:14px;border-radius:12px;border:1px solid var(--rule);background:var(--bg);color:var(--ink)}
.how .asks button:hover{border-color:var(--c)}
.how .asks button[aria-pressed=true]{background:var(--c);border-color:var(--c);color:var(--on)}
.how .top{display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;margin-bottom:12px}
.how .set{display:inline-flex;flex-wrap:wrap;background:var(--panel);border:1px solid var(--rule);border-radius:12px;padding:3px}
.how .set button{border:0;background:transparent;border-radius:9px;min-height:44px;padding:6px 14px;font-size:15px;color:var(--ink)}
.how .set button[aria-pressed=true]{background:var(--ink);color:var(--bg)}
.how .map{position:relative;overflow-x:auto;border:1px solid var(--rule);border-radius:14px;background:var(--bg)}
.how svg{display:block;width:100%;min-width:820px;height:auto}
.how .zone rect{fill:color-mix(in srgb,var(--c) 5%,var(--bg));stroke:transparent;stroke-width:2.5}
.how .zone.on rect{fill:color-mix(in srgb,var(--c) 17%,var(--bg));stroke:var(--c)}
.how .zone:not(.on) text{opacity:.7}
.how .zone.on text{font-size:13px;font-weight:700}
.how .zone text{font:600 12px Inter,system-ui,sans-serif;fill:var(--c)}
.how .node rect{fill:var(--bg);stroke:color-mix(in srgb,var(--c) 38%,var(--bg));stroke-width:1.5}
.how .node .a{font:600 14px Inter,system-ui,sans-serif;fill:var(--ink)}
.how .node .b{font:11.5px Inter,system-ui,sans-serif;fill:var(--soft)}
.how.code .node .a{font:600 12.5px var(--mono)}
.how .node.on rect{fill:var(--c);stroke:var(--c)}
.how .node.on text{fill:var(--on)}
.how .edge path{fill:none;stroke:var(--soft);opacity:.45;stroke-width:1.5;marker-end:url(#how-a)}
.how .edge text{display:none;font:600 12px Inter,system-ui,sans-serif;fill:var(--ink);paint-order:stroke;stroke:var(--bg);stroke-width:5px;stroke-linejoin:round}
.how .edge.on path{stroke:var(--ink);opacity:1;stroke-width:2.5;stroke-dasharray:7 5}
.how .edge.on text{display:block}
.how .steps2{display:flex;gap:6px;overflow-x:auto;padding:14px 2px 12px}
.how .steps2 button{flex:none;border-radius:999px;font-size:15px;color:var(--ink)}
.how .steps2 button[aria-current=step]{background:var(--ink);border-color:var(--ink);color:var(--bg)}
.how .say{background:var(--bg);border:1px solid var(--rule);border-radius:14px;padding:20px}
.how .say h3,.how .get h3{font-family:"Libre Caslon Text",Georgia,serif;font-weight:400;font-size:25px;margin:0 0 8px}
.how .say p{font-size:17px;margin:0 0 14px}
.how .say pre{background:var(--panel);margin:0 0 14px}
.how .pickset{margin:0 auto 16px;display:flex;width:fit-content;max-width:100%}
.how dl{margin:0;font-size:15px;line-height:1.45}.how dl[hidden]{display:none}.how dt{font-weight:600}.how dd{margin:0 0 10px}.how dd:last-child{margin:0}.how dd a{color:inherit;text-underline-offset:3px}
.how .top{scroll-margin-top:72px}.how .walkers{display:flex;gap:8px}
.how .get{background:var(--c);color:var(--on);border-radius:14px;padding:22px;margin-bottom:26px;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px 40px;align-items:start}
.how .get:has(dl[hidden]) code{align-self:center}
.how .get p{margin:0;font-size:18px}
.how .get code{display:block;background:color-mix(in srgb,var(--on) 14%,var(--c));color:inherit;border-radius:8px;padding:12px;font-size:14px}
:root .how .get code{overflow-wrap:anywhere}
.how .go2{display:flex;flex-wrap:wrap;gap:8px;}
.how .go2 a,.how .go2 button{display:inline-flex;align-items:center;min-height:44px;padding:8px 16px;border-radius:999px;border:1px solid currentColor;background:transparent;color:inherit;font-size:15px;font-weight:600;text-decoration:none}
.how .go2 .first{background:var(--on);color:var(--c);border-color:var(--on)}
.how .get :focus-visible{outline-color:var(--on)}
@media(prefers-reduced-motion:no-preference){.how .zone rect,.how .node rect{transition:fill .25s,stroke .25s}.how .edge.on path{animation:how-run 1s linear infinite}@keyframes how-run{to{stroke-dashoffset:-24}}}
@media(min-width:901px){.how .steps2{flex-wrap:wrap}}
@media(max-width:900px){.how .asks{grid-template-columns:repeat(2,minmax(0,1fr))}.how .get{grid-template-columns:minmax(0,1fr);gap:16px}}
@media(max-width:480px){.how .asks button{font-size:15px;padding:12px}.how .set{display:flex}.how .set button{flex:1 1 auto;padding:6px 10px}}
`}));

const only = view => view ? ` v-${view}` : '';
const side = owner => ` data-side="${REPO[owner] ? owner : 'out'}"`;
root.dataset.side = PKG;
root.className = 'how';
root.innerHTML = `
<div class="set pickset" role="group" aria-label="Questions"><button type="button" data-set="risks">What if it goes wrong?</button><button type="button" data-set="needs">What can it do for me?</button></div>
<div class="asks" role="group" aria-label="Pick a question"></div>
<div class="get"><div aria-live="polite"><h3></h3><p></p><button type="button" class="also" data-jump hidden></button></div><dl><dt>Where it stops</dt><dd class="limit"></dd><dt>The test for it</dt><dd><a class="proof"></a></dd></dl><code>composer require ikidnapmyself/${REPO[PKG]}</code><div class="go2"><a class="first" href="#try"></a><a href="#start">Add it to your app</a><button type="button" data-copy-install>Copy command</button><a href="https://github.com/ikidnapmyself/${REPO[PKG]}">GitHub</a></div></div>
<div class="top"><div class="set" role="group" aria-label="What to show">${Object.entries(VIEWS).map(([id, [label]]) => `<button type="button" data-show="${id}">${label}</button>`).join('')}</div><div class="set" role="group" aria-label="Level of detail"><button type="button" data-level="plain">In plain words</button><button type="button" data-level="code">In code</button></div></div>
<div class="stage"><div class="map" tabindex="0" role="group" aria-label="Diagram of the package. The text below describes the highlighted step.">
  <svg viewBox="0 0 980 455" aria-hidden="true">
    <defs><marker id="how-a" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" markerUnits="userSpaceOnUse" orient="auto"><path d="M0,0L10,5L0,10z" style="fill:var(--ink);stroke:none;opacity:1;animation:none"/></marker></defs>
    ${ZONES.map(([id, x, w, label, y, height]) => `<g class="zone${only(ONLY[id])}" data-owner="${id}"${side(id)}><rect x="${x}" y="${y}" width="${w}" height="${height}" rx="10"/><text x="${x + 12}" y="${y + 28}">${label}</text></g>`).join('')}
    ${Object.entries(EDGES).map(([id, [d, label, x, y, anchor = 'start']]) => `<g class="edge${only(ONLY[id] ?? id.split('_').map(n => ONLY[NODES[n][3]]).find(Boolean))}" data-edge="${id}"><path d="${d}"/><text x="${x}" y="${y}" text-anchor="${anchor}">${label}</text></g>`).join('')}
    ${Object.entries(NODES).map(([id, [x, y, w, owner]]) => `<g class="node${only(ONLY[owner])}" data-node="${id}" data-owner="${owner}"${side(owner)}><rect x="${x}" y="${y}" width="${w}" height="52" rx="8"/><text class="a" x="${x + 11}" y="${y + 22}"></text><text class="b" x="${x + 11}" y="${y + 40}"></text></g>`).join('')}
  </svg>
</div><button type="button" class="explore" data-explore><span>Explore it</span></button></div>
<div class="steps2" role="group" aria-label="Steps">${Object.keys(STEPS).map(id => `<button type="button" data-how-step="${id}">${STEPS[id].name}</button>`).join('')}</div>
<div class="say"><div aria-live="polite"><h3></h3><p></p></div><pre hidden></pre><div class="walkers"><button type="button" data-move="-1">Back</button><button type="button" class="main" data-move="1">Next step</button></div></div>
<div class="get offer v-${OFFER.view}" data-side="billing"><div><h3>${OFFER.title}</h3><p>${OFFER.text}</p></div><div><code>composer require ikidnapmyself/laravel-ai-billing</code><div class="go2" style="margin-top:14px"><a class="first" href="${PKG === 'billing' ? '' : 'https://ikidnapmyself.github.io/laravel-ai-billing/'}#try">Try AI billing</a><button type="button" data-copy-install>Copy command</button><a href="https://github.com/ikidnapmyself/laravel-ai-billing">GitHub</a></div></div></div>`;

const one = selector => root.querySelector(selector);
const all = selector => [...root.querySelectorAll(selector)];
const state = {set: 'risks', ask: RISKS[0], level: 'plain', step: RISKS[0].step, view: START, open: false};

function renderAsks() {
  one('.asks').innerHTML = SETS[state.set].map(q => `<button type="button" data-need="${q.id}">${esc(q.ask)}</button>`).join('');
  all('[data-set]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.set === state.set)));
}

function render(scroll) {
  const {ask, level} = state;
  const mine = Object.keys(NODES).filter(id => NODES[id][3] === PKG);
  const step = state.open ? STEPS[state.step] : {...STEPS[state.step], on: mine, via: Object.keys(EDGES).filter(id => id.split('_').every(n => mine.includes(n)))};
  root.classList.toggle('idle', !state.open);
  root.classList.toggle('code', level === 'code');
  root.dataset.view = state.view;
  one('.map svg').setAttribute('viewBox', VIEWS[state.view][1]);
  all('.set [data-show]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.show === state.view)));
  all('[data-how-step]').forEach(b => b.hidden = !flow().includes(b.dataset.howStep));
  all('[data-need]').forEach(b => b.setAttribute('aria-pressed', String(ask.id === b.dataset.need)));
  all('[data-level]').forEach(b => b.setAttribute('aria-pressed', String(level === b.dataset.level)));
  all('.zone').forEach(g => g.classList.toggle('on', step.on.some(id => NODES[id][3] === g.dataset.owner)));
  all('.node').forEach(g => {
    const [title, note] = NODES[g.dataset.node][level === 'code' ? 5 : 4];
    g.classList.toggle('on', step.on.includes(g.dataset.node));
    g.querySelector('.a').textContent = title;
    g.querySelector('.b').textContent = note;
  });
  all('.edge').forEach(g => g.classList.toggle('on', step.via.includes(g.dataset.edge)));
  all('[data-how-step]').forEach(b => b.dataset.howStep === state.step ? b.setAttribute('aria-current', 'step') : b.removeAttribute('aria-current'));
  one('.say h3').textContent = step.name;
  one('.say p').textContent = level === 'code' ? step.code : step.plain;
  one('.say pre').hidden = level !== 'code';
  one('.say pre').textContent = step.run;
  const at = flow().indexOf(state.step);
  one('[data-move="-1"]').disabled = at === 0;
  one('[data-move="1"]').disabled = at === flow().length - 1;
  one('.get h3').textContent = ask.ask;
  one('.get p').textContent = ask.answer;
  one('.also').hidden = !ask.more;
  [one('.also').textContent, one('.also').dataset.show] = ask.more ?? ['', ''];
  one('.get dl').hidden = !ask.test;
  one('.get .first').textContent = ask.test ? 'Try to break it' : 'Try it in your browser';
  if (ask.test) {
    one('.limit').textContent = ask.limit;
    one('.proof').textContent = ask.test[1];
    one('.proof').href = `https://github.com/ikidnapmyself/${REPO[PKG]}/blob/main/tests/${ask.test[0]}`;
  }
  if (scroll) {
    const map = one('.map');
    const boxes = step.on.map(id => NODES[id]);
    const left = Math.min(...boxes.map(n => n[0])), right = Math.max(...boxes.map(n => n[0] + n[2]));
    map.scrollTo({left: (left + right) / 2 * one('svg').clientWidth / 980 - map.clientWidth / 2, behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
    const chips = one('.steps2');
    chips.scrollLeft = one('[aria-current=step]').offsetLeft - chips.offsetLeft - 16;
  }
}

root.addEventListener('click', async event => {
  const button = event.target.closest('button');
  if (!button) return;
  const {need, level, howStep: step, move, set} = button.dataset;
  if ('copyInstall' in button.dataset) {
    try { await navigator.clipboard.writeText(button.closest('.get').querySelector('code').textContent); button.textContent = 'Copied'; } catch { button.textContent = 'Select and copy'; }
    setTimeout(() => button.textContent = 'Copy command', 1600);
    return;
  }
  state.open = true;
  if (set) { state.set = set; renderAsks(); }
  if (set || need) {
    state.ask = need ? SETS[state.set].find(q => q.id === need) : SETS[state.set][0];
    state.step = state.ask.step;
    state.view = STEPS[state.step].view ?? state.view;
  }
  if (button.dataset.show) {
    state.view = button.dataset.show;
    state.step = VIEWS[state.view][2] ?? state.ask.step;
  }
  if (level) state.level = level;
  if (step) state.step = step;
  if (move) state.step = flow()[flow().indexOf(state.step) + Number(move)];
  render(true);
  if ('explore' in button.dataset) one('[aria-current=step]').focus({preventScroll: true});
  if ('jump' in button.dataset) one('.top').scrollIntoView({behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
});
renderAsks();
render(true);
}
