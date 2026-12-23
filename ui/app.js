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
const statusPath = location.pathname + location.search + '&sp_status=1'
let expectedAddress, qrImage, refreshed=0, generation=0, reserved=''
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
    state='unavailable'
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
    review:t('Needs review. Do not pay again.','待核对，请勿再次付款。'),confirming:t('Waiting for confirmation. Do not resend.','等待链上确认，请勿重复付款。'),
    expired:t('Payment window closed','支付已过期'),unavailable:t('Verification unavailable. Do not pay.','暂时无法验款，请勿支付。')
  }
  put('state',labels[state])
  show('active',active)
  show('auto',active && test && Number(a.amount)<100)
  put('auto',t('Pay with free coins · no wallet','免钱包支付测试币'))
  put('connect',account?account.slice(0,6)+'…'+account.slice(-4):t('Connect wallet','连接钱包'))
  show('send',Boolean(account))
  put('send',t('Switch & pay','切换网络并付款'))
  show('faucet',test && !!a?.address && state==='pending' && !submitted)
  put('faucetLabel',t('Get free coins for a wallet','输入钱包地址领取测试币'))
  put('claim',t('Request test USDSP','领取测试 USDSP'))
  put('funded',t('Faucet transaction ↗','查看领币交易 ↗'))
  put('qrLabel',t('Or scan address · exact amount only','或扫码获取地址 · 请按准确金额转账'))
  put('copy',t('Copy','复制地址'))
  put('scan',t('Explorer ↗','浏览器 ↗'))
  put('receipt',t('View transaction ↗','查看交易 ↗'))
  put('back',t('Return to shop','返回商户'))
  put('warning',t('Stop if your wallet shows a security warning. Never share a recovery phrase.','如钱包出现安全警告，请停止操作。不要提供助记词。'))
  const done=['paid','test_paid','review','expired'].includes(state)
  const paid=['paid','test_paid'].includes(state)
  show('done',done)
  put('badge',paid?'✓':'!')
  put('result',labels[state])
  put('detail',test?t('No fulfillment. Test coins have no monetary value.','未触发发货，测试币没有实际价值。'):paid?t('The shop verifies settlement separately.','商户将独立核验到账结果。'):t('Contact the shop before taking any further action.','请先联系商户核对。'))
  if (state==='expired' && !submitted) put('detail',t(
    'If you sent funds, contact the shop. Otherwise return to checkout after two minutes for a new address, subject to verification.',
    '已经转账请联系商户核对。未转账可在过期两分钟后返回商店重新结账，核验通过后才会生成新地址。'))
  if (state==='expired' && submitted) put('detail',t('Check your wallet and contact the shop. Do not pay again.','请检查钱包并联系商户，切勿重复转账。'))
  put('message',issue)
  for (const b of document.querySelectorAll('button:not(#language)')) b.disabled=busy || state==='loading'
  remaining()
}
async function check() {
  const ticket=generation
  assert(/^[1-9][0-9]*$/.test(id))
  const data=await request(statusPath)
  const invoice=data.invoice
  assert(invoice.id===new URLSearchParams(location.search).get('sp_ref'))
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
async function reserve(key,claim) {
  return new Promise((resolve,reject)=>{
    const open=indexedDB.open('collect:checkout',1)
    let cancelled=false
    open.onerror=open.onblocked=()=>{
      cancelled=true
      reject(Error('Storage unavailable'))
    }
    open.onupgradeneeded=()=>open.result.createObjectStore('payments')
    open.onsuccess=()=>{
      const db=open.result
      if (cancelled) return db.close()
      try {
        const tx=db.transaction('payments','readwrite')
        tx.onabort=()=>reject(Error('Storage unavailable'))
        tx.objectStore('payments').get(key).onsuccess=()=>{
          try { resolve(claim()) } catch (error) { reject(error) }
        }
      } catch(error) { reject(error) }
      finally { db.close() }
    }
  })
}
async function protect(verify,send) {
  await preflight()
  const ticket=generation
  const key=lock()
  const claim=()=>{
    assert(ticket===generation && !document.hidden && state==='pending' && !submitted &&
      Date.now()-refreshed<10000 && Date.now()+15000<a.expiresAt && !localStorage.getItem(key))
    reserved='waiting:'+crypto.randomUUID()
    localStorage.setItem(key,reserved)
    submitted=true
    return send()
  }
  if (navigator.locks) return navigator.locks.request(key,{ifAvailable:true},async held=>{
    assert(held)
    await verify()
    return claim()
  })
  await verify()
  return reserve(key,claim)
}
function action(id,fn) {
  $(id).onclick=async()=>{
    if (busy || document.hidden || !a?.address || state!=='pending' || submitted) return
    reserved=''
    busy=true
    issue=t('Working…','处理中…')
    draw()
    try { await fn(); issue='' }
    catch(e) {
      if (e?.code===4001 && id==='send' && reserved && localStorage.getItem(lock())===reserved) {
        localStorage.removeItem(lock())
        submitted=false
      }
      if (['send','auto'].includes(id) && !submitted && state==='pending') state='unavailable'
      issue=submitted?t('Check the transaction before retrying.','请先核对交易，勿重复支付。'):
        id==='connect'?t('Open in an EVM wallet browser and approve connection.','请使用支持 EVM 的钱包浏览器并授权连接。'):
        t('Could not complete. Check wallet, address, network or faucet limits.','未能完成，请核对钱包、地址、网络或水龙头限额。')
    }
    finally {busy=false;draw(); if (['send','auto'].includes(id) && state==='unavailable') poll()}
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
