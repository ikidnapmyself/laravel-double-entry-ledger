// The same file in docs/ of all three packages.
{
const root = document.getElementById('call-app');
const HOLD = 90, PRICE = 60, TOPUP = 500;
const euro = cents => (cents < 0 ? '−' : '') + '€' + (Math.abs(cents) / 100).toFixed(2);
const start = () => ({wallet: TOPUP, held: 0, calls: 0, failed: 0, paid: 0, phase: 'ready', last: null, lit: [], say: 'Ann has €5.00 of credit. Make an AI call for her.'});
let s = start();

const ACTIONS = {
  call() {
    if (s.wallet <= 0) return {phase: 'empty', last: null, lit: ['billing', 'ledger'], say: 'Refused. Ann’s credit is gone, so the call is never sent and costs you nothing.'};
    const held = Math.min(HOLD, s.wallet);
    return {wallet: s.wallet - held, held, phase: 'flight', last: null, lit: ['billing', 'ledger'], say: `${euro(held)} is set aside before the call goes out. How does it end?`};
  },
  works() {
    const wallet = s.wallet + s.held - PRICE;
    return {wallet, held: 0, calls: s.calls + 1, paid: s.paid + PRICE, phase: 'ready', last: 'works', lit: ['tracker', 'billing', 'ledger'],
      say: s.held >= PRICE ? `The call cost ${euro(PRICE)}. Ann pays that, and ${euro(s.held - PRICE)} goes back to her wallet.` : `The call cost ${euro(PRICE)}, more than Ann had left. She keeps the reply, and her wallet goes below zero.`};
  },
  fails() {
    return {wallet: s.wallet + s.held, held: 0, failed: s.failed + 1, phase: 'ready', last: null, lit: ['tracker', 'billing', 'ledger'], say: `The call failed. All ${euro(s.held)} goes back, so Ann pays nothing.`};
  },
  again: () => ({last: null, lit: ['billing'], say: 'The same charge came in twice. It has the same id, so nothing more is taken.'}),
  topup: () => ({wallet: s.wallet + TOPUP, phase: 'ready', last: null, lit: ['ledger'], say: `Ann adds ${euro(TOPUP)}. It’s one more booking in the ledger.`}),
  reset: start,
};
const buttons = () => s.phase === 'flight' ? [['works', 'It works', 1], ['fails', 'It fails']]
  : s.phase === 'empty' ? [['topup', 'Top up €5.00', 1], ['reset', 'Start over']]
  : [['call', s.calls + s.failed ? 'Make another call' : 'Make an AI call', 1], ...(s.last === 'works' ? [['again', 'Send the charge twice']] : []), ...(s.calls + s.failed ? [['reset', 'Start over']] : [])];

function render() {
  const values = {
    tracker: [['Calls that worked', s.calls], ['Calls that failed', s.failed], ['Cost to you', '$' + (s.calls * 39 / 100).toFixed(2)]],
    billing: [['Set aside', euro(s.held)], ['Charged so far', euro(s.paid)]],
    ledger: [['Ann’s wallet', euro(s.wallet)]],
  };
  for (const [name, rows] of Object.entries(values)) {
    const card = root.querySelector(`[data-part="${name}"]`);
    card.classList.toggle('lit', s.lit.includes(name));
    card.querySelector('dl').innerHTML = rows.map(([label, value]) => `<div><dt>${label}</dt><dd>${value}</dd></div>`).join('');
  }
  const total = Math.max(TOPUP, s.wallet + s.held);
  root.querySelector('.call-free').style.width = Math.max(0, s.wallet) / total * 100 + '%';
  root.querySelector('.call-held').style.width = s.held / total * 100 + '%';
  root.querySelector('.call-say').textContent = s.say;
  root.querySelector('.call-acts').innerHTML = buttons().map(([id, label, main]) => `<button type="button" data-call="${id}"${main ? ' class="main"' : ''}>${label}</button>`).join('');
}
root.addEventListener('click', event => {
  const id = event.target.closest('[data-call]')?.dataset.call;
  if (!id) return;
  s = {...s, ...ACTIONS[id]()};
  render();
  root.querySelector('.call-acts button').focus({preventScroll: true});
});
root.querySelector('.call-play').hidden = false;
root.querySelector('.call-bar').hidden = false;
render();
}
