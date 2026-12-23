import test from 'node:test'
import assert from 'node:assert/strict'
import { ZeroAddress, parseUnits } from 'ethers'
import { automatic, claim, send } from './network.js'

const from='0x'+'1'.repeat(40)
const sp={chainId:78756, token:ZeroAddress, symbol:'USDSP', address:'0x'+'2'.repeat(40), amount:'10.60',expiresAt:Date.now()+60000}
const bsc={...sp,chainId:56,token:'0x55d398326f99059fF775485246999027B3197955',symbol:'USDT'}
const hash='0x'+'a'.repeat(64)
const protect = (w,before=()=>{}) => async (verify,submit)=>{
  before()
  await verify()
  w.protected=true
  return submit()
}
function provider(){
  return {chain:'0x38',added:false,protected:false,async request({method,params}){
    if(method==='eth_chainId') return this.chain
    if(method==='eth_accounts') return [from]
    if(method==='wallet_switchEthereumChain'){
      if(!this.added) throw {code:4902}
      this.chain=params[0].chainId
      return
    }
    if(method==='wallet_addEthereumChain'){
      this.metadata=params[0]
      this.added=true
      return
    }
    assert.equal(method,'eth_sendTransaction')
    assert.ok(this.protected)
    this.tx=params[0]
    return hash
  }}
}
test('add missing SP network, switch and send exact native value',async()=>{
  const w=provider()
  assert.equal(await send(sp,w,from,protect(w)),hash)
  assert.equal(w.chain,'0x133a4')
  assert.deepEqual(w.metadata,{chainId:'0x133a4',chainName:'Stapleport Testnet',
    nativeCurrency:{name:'Stapleport USD',symbol:'USDSP',decimals:18},
    rpcUrls:['https://rpc-test.stapleport.com'],blockExplorerUrls:['https://blockscan-test.stapleport.com']})
  assert.deepEqual(w.tx,{from,to:sp.address,value:'0x'+parseUnits('10.60').toString(16)})
})
test('refuse a chain change during checkout',async()=>{
  const w=provider()
  await assert.rejects(send(sp,w,from,protect(w,()=>{w.chain='0x38'})),/Verification failed/)
  assert.equal(w.tx,undefined)
})
test('BSC uses a fixed token transfer with no native value',async()=>{
  const w=provider()
  w.chain='0x1'
  await send(bsc,w,from,protect(w))
  assert.deepEqual(w.metadata,{chainId:'0x38',chainName:'BNB Smart Chain Mainnet',
    nativeCurrency:{name:'BNB Chain Native Token',symbol:'BNB',decimals:18},
    rpcUrls:['https://bsc-dataseed1.bnbchain.org'],blockExplorerUrls:['https://bscscan.com']})
  const data='0xa9059cbb'+bsc.address.slice(2).padStart(64,'0')+parseUnits('10.60').toString(16).padStart(64,'0')
  assert.deepEqual(w.tx,{from,to:bsc.token,value:'0x0',data})
})
test('no faucet or automatic payment on BSC',async()=>{
  await assert.rejects(automatic(bsc,()=>{}),/Verification failed/)
  await assert.rejects(claim(bsc,from),/Verification failed/)
})

test('no transfer when the server rejects a stale checkout',async()=>{
  const w=provider()
  await assert.rejects(send(bsc,w,from,()=>{throw Error('No longer payable')}),/No longer payable/)
  assert.equal(w.tx,undefined)
})
test('no transfer when account changes during verification',async()=>{
  const w=provider()
  await assert.rejects(send(bsc,w,from,protect(w,()=>{
    const call=w.request.bind(w)
    w.request=async args=>args.method==='eth_accounts'?[sp.address]:call(args)
  })),/Verification failed/)
  assert.equal(w.protected,false)
  assert.equal(w.tx,undefined)
})
