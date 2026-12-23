/**
 * @package paygw_stapleport
 * @copyright 2026 ZWJKFLC
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
import QRCode from 'qrcode'
import {getAddress} from 'ethers'
import {assert,automatic,claim,explorer,isTest,request,send,validate,validHash} from './network.js'

const $ = id => document.getElementById(id)
const show = (id,visible=true) => { $(id).hidden = !visible }
const put = (id,text) => { $(id).textContent = text }
let zh = navigator.language.startsWith("zh")
const t = (en,cn) => zh ? cn : en
let a, account, busy=false, polling=false, submitted=false, state='loading', rate='', issue=''
const id = new URLSearchParams(location.search).get('sp_order')
const statusPath = location.search+'&status=1'
let expectedAddress, qrImage, refreshed=0, generation=0
const lock = ()=>'collect:sent:'+a.id
function link(el,hash) {
  if (!validHash(hash)) return
  $(el).href=explorer(a)+'/tx/'+hash
  show(el)
}
function remaining() {
  if (!a) return
  const s=Math.max(0,Math.ceil((a.expiresAt-Date.now())/1000))
  put('time',['pending','confirming','unavailable'].includes(state) ? [Math.floor(s/60),s%60].map(v=>String(v).padStart(2,'0')).join(':') : '')
  if (state==='pending' && (!s || Date.now()-refreshed>=10000)) {
    state=s?'unavailable':'expired'
    draw()
  }
}
function draw() {
  const test = !a || isTest(a)
  const active = !!a?.address && state==='pending' && !submitted && !busy && !document.hidden
  put('address',active?a.address:'')
  if (active) {
    if (!$('qr').hasAttribute('src')) $('qr').src=qrImage
    $('scan').href=explorer(a)+'/address/'+a.address
  } else {
    $('qr').removeAttribute('src')
    $('scan').removeAttribute('href')
  }
  document.documentElement.lang=zh?'zh':'en'
  put('language',zh?'English':'中文')
  put('network',!a?'Collect':test?'Stapleport Testnet · 78756':'BNB Smart Chain Mainnet · 56')
  put('title',t('Order total','订单金额'))
  put('total',a?a.amount+' '+a.symbol:'…')
  put('rate',rate)
  put('note',!a?'':test?t('Only free test coins. No delivery or real purchase.','只使用免费测试币，不会实际购买或发货。'):t('Real payment. Send only USDT on BSC. Keep BNB for gas.','正式付款。只接受 BSC 上的 USDT，保留 BNB 支付手续费。'))
  const labels = {
    loading:t('Checking…','正在核对…'),pending:submitted?t('Sent or awaiting signature. Do not resend.','已发起付款或等待签名，请勿重复付款。'):t('Waiting for payment · checking automatically','等待付款 · 自动验款中'),
    test_paid:t('Test payment confirmed','测试已到账'), paid:t('Payment confirmed','已确认收款'),
    review:t('Needs review. Do not pay again.','待核对，请勿再次付款。'),confirming:t('Waiting for confirmation','等待链上确认'),
    expired:t('Payment window closed','支付已过期'),unavailable:t('Verification unavailable. Do not pay.','暂时无法验款，请勿支付。')
  }
  put('state',labels[state])
  show('active',active)
  const canLock=typeof navigator.locks?.request==='function'
  show('connect',canLock)
  show('auto',canLock && active && test && Number(a.amount)<100)
  put('auto',t('Pay with free coins · no wallet','免钱包支付测试币'))
  put('connect',account?account.slice(0,6)+'…'+account.slice(-4):t('Connect wallet','连接钱包'))
  show('send',canLock && Boolean(account))
  put('send',t('Switch & pay','切换网络并付款'))
  show('faucet',test && !!a?.address && state==='pending' && !submitted)
  put('faucetLabel',t('Get free coins for a wallet','输入钱包地址领取测试币'))
  put('claim',t('Request test USDSP','领取测试 USDSP'))
  put('funded',t('Faucet transaction ↗','查看领币交易 ↗'))
  put('qrLabel',t('Or scan address · exact amount only','或扫码获取地址 · 请按准确金额转账'))
  put('copy',t('Copy','复制地址'))
  put('scan',t('Explorer ↗','浏览器 ↗'))
  put('receipt',t('View transaction ↗','查看交易 ↗'))
  put('back',t('Return to course','返回课程'))
  put('warning',t('Stop if your wallet shows a security warning. Never share a recovery phrase.','如钱包出现安全警告，请停止操作。不要提供助记词。'))
  const done=['paid','test_paid','review','expired'].includes(state)
  const paid=['paid','test_paid'].includes(state)
  show('done',done)
  put('badge',paid?'✓':'!')
  put('result',labels[state])
  put('detail',test?t('No fulfillment. Test coins have no monetary value.','未触发发货，测试币没有实际价值。'):paid?t('Course enrolment confirmed.','已完成课程报名。'):t('Contact course support before taking any further action.','请先联系课程客服核对。'))
  put('message',issue || (active && !canLock?t('Wallet sending requires a browser with Web Locks. Use only one tab.',
    '浏览器不支持跨页互斥，无法直接唤起钱包。请只使用一个付款页面。'):''))
  for (const b of document.querySelectorAll('button:not(#language)')) b.disabled=busy || state==='loading'
  remaining()
}
async function check() {
  const ticket=generation
  assert(/^[1-9][0-9]*$/.test(id))
  const data=await request(statusPath)
  const invoice=data.invoice
  assert(['pending','confirming','unavailable','test_paid','paid','expired','review'].includes(data.state))
  if (a) assert(JSON.stringify({...a,address:null})===JSON.stringify({...invoice,address:null}))
  if (data.state==='pending') {
    validate(invoice)
    assert(!expectedAddress || expectedAddress===invoice.address)
    if (!expectedAddress) {
      qrImage=await QRCode.toDataURL(invoice.address,{margin:4,width:296})
      expectedAddress=invoice.address
    }
  } else assert(invoice.address===null)
  assert(ticket===generation && !document.hidden)
  a=invoice
  const saved=localStorage.getItem(lock())
  submitted=!!saved
  link('receipt',saved)
  refreshed=Date.now()
  rate=data.rate.replace(/ · (\d{4}-\d{2}-\d{2})$/, '\n$1')
  if (['test_paid','paid','expired','review'].includes(data.state)) {
    $('back').href=data.back
    show('back')
  }
  return data.state
}
async function poll() {
  if (polling || document.hidden || busy || ['paid','test_paid','expired','review'].includes(state)) return
  polling=check()
  try { state=await polling; if (state!=='pending') issue='' }
  catch {state='unavailable'}
  finally {polling=false; draw()}
}
async function preflight() {
  const ticket=generation
  if (polling) await polling
  assert(!submitted && !localStorage.getItem(lock()) && state==='pending')
  state='unavailable'
  state=await check()
  assert(ticket===generation && !document.hidden && state==='pending' && Date.now()+15000<a.expiresAt && !localStorage.getItem(lock()))
}
async function protect(verify,submit) {
  assert(navigator.locks && typeof navigator.locks.request==='function')
  const key=lock()
  const ticket=generation
  return navigator.locks.request(key,{ifAvailable:true},async held=>{
    assert(held)
    await preflight()
    await verify()
    assert(ticket===generation && !document.hidden && !localStorage.getItem(key) && !submitted &&
      state==='pending' && Date.now()-refreshed<10000 && Date.now()+15000<a.expiresAt)
    const waiting='waiting:'+crypto.randomUUID()
    localStorage.setItem(key,waiting)
    submitted=true
    try {
      return await submit()
    } catch (error) {
      if (error?.code===4001 && localStorage.getItem(key)===waiting) {
        localStorage.removeItem(key)
        submitted=false
      }
      throw error
    }
  })
}
function action(id,fn) {
  $(id).onclick=async()=>{
    if (busy || document.hidden || !a?.address || state!=='pending' || submitted) return
    busy=true
    issue=t('Working…','处理中…')
    draw()
    try { await fn(); issue='' }
    catch(e) {
      if ((id==='send' || id==='auto') && !submitted && state==='pending') {
        state='unavailable'
        try { state=await check() } catch {}
      }
      issue=submitted?t('Check the transaction before retrying.','请先核对交易，勿重复支付。'):
        id==='connect'?t('Open in an EVM wallet browser and approve connection.','请使用支持 EVM 的钱包浏览器并授权连接。'):
        t('Could not complete. Check wallet, address, network or faucet limits.','未能完成，请核对钱包、地址、网络或水龙头限额。')
    }
    finally {busy=false;draw()}
  }
}
$('language').onclick=()=>{zh=!zh;draw()}
action('connect',async()=>{
  account=getAddress((await window.ethereum.request({method:'eth_requestAccounts'}))[0])
  $('target').value=account
})
action('claim',async()=>link('funded',await claim(a,$('target').value.trim())))
action('copy',async()=>{
  await preflight()
  await navigator.clipboard.writeText(a.address)
  setTimeout(()=>put('copy',t('Copied','已复制')),0)
  setTimeout(draw,1800)
})
for (const name of ['auto','send']) action(name,async()=>{
  const tx=await (name==='auto'?automatic(a,protect):send(a,window.ethereum,account,protect))
  localStorage.setItem(lock(),tx)
  link('receipt',tx)
})
async function init(){
  const invalidate=()=>{
    generation++
    if (state==='pending') state='unavailable'
    draw()
  }
  window.addEventListener('storage',e=>{
    if (a && (e.key===null || e.key===lock())) {invalidate(); poll()}
  })
  window.addEventListener('pagehide',invalidate)
  window.addEventListener('pageshow',e=>{if (e.persisted) poll()})
  document.addEventListener('visibilitychange',()=>document.hidden?invalidate():poll())
  draw()
  await poll()
  setInterval(remaining,1000)
  setInterval(poll,5000)
}
if (window.top===window.self) init()
