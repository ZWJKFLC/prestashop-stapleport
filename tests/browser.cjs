const assert = require('node:assert/strict')
const path = require('node:path')
const {chromium} = require('playwright-core')

async function run() {
  const browser = await chromium.launch({executablePath:process.env.BROWSER_BIN, headless:true})
  try {
    const context = await browser.newContext()
    const page = await context.newPage()
    page.setDefaultTimeout(12000)
    const checkout = path.resolve(__dirname, '../stapleport/checkout.html')
    const invoice = {
      id:'test0001', amount:'1.00', address:'0x'+'2'.repeat(40), chainId:78756, symbol:'USDSP',
      token:'0x'+'0'.repeat(40), expiresAt:Date.now()+300000
    }
    let state='pending'
    const errors=[]
    page.on('pageerror',error=>errors.push(error))
    await page.addInitScript(()=>{
      window.copies=[]
      const from='0x'+'1'.repeat(40)
      window.sent=0
      window.ethereum={async request({method}){
        if(method==='eth_requestAccounts') return [from]
        if(method==='eth_accounts') return [++window.accountCheck===2 && window.scenario==='account'?'0x'+'3'.repeat(40):from]
        if(method==='eth_chainId') return ++window.chainCheck===2 && window.scenario==='switch'?'0x38':'0x133a4'
        if(method==='eth_sendTransaction'){
          window.sent++
          if(window.scenario==='reject') throw {code:4001}
          if(window.scenario==='timeout') throw Error('timeout')
          return '0x'+'a'.repeat(64)
        }
        throw Error(method)
      }}
      Object.defineProperty(navigator,'clipboard',{value:{writeText:value=>window.copies.push(value)}})
    })
    await page.route('**/*',async route=>{
      const url=new URL(route.request().url())
      if (url.origin!=='https://shop.example') return route.abort()
      if (route.request().isNavigationRequest()) return route.fulfill({path:checkout,contentType:'text/html'})
      if (!url.searchParams.has('sp_status') || state==='error') return route.fulfill({status:409})
      await route.fulfill({json:{state,rate:'USD',invoice:{...invoice,address:state==='pending'?invoice.address:null}}})
    })
    const hidden=async()=>{
      assert.equal(await page.locator('#active').isVisible(),false)
      assert.equal(await page.locator('#address').textContent(),'')
      assert.equal(await page.locator('#scan').getAttribute('href'),null)
      assert.equal(await page.locator('#qr').getAttribute('src'),null)
    }
    await page.goto('https://shop.example/?sp_order=1&sp_ref=test0001')
    await page.locator('#copy').click()
    await page.locator('#active').waitFor()
    assert.deepEqual(await page.evaluate(()=>window.copies),[invoice.address])
    state='confirming'
    await page.locator('#copy').click()
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('confirmation'))
    await hidden()
    assert.deepEqual(await page.evaluate(()=>window.copies),[invoice.address])
    state='test_paid'
    await page.reload()
    await page.locator('#done').waitFor()
    await hidden()
    state='pending'
    await page.reload()
    await page.locator('#active').waitFor()
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')))
    await hidden()
    await page.reload()
    await page.locator('#active').waitFor()
    state='error'
    await page.locator('#copy').click()
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('unavailable'))
    await hidden()
    assert.deepEqual(await page.evaluate(()=>window.copies),[])
    state='pending'
    for (const query of ['sp_order=1','sp_order=1&sp_ref=test0002']) {
      await page.goto('https://shop.example/?'+query)
      await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('unavailable'))
      await hidden()
    }
    await page.goto('https://shop.example/?sp_order=1&sp_ref=test0001')
    await page.locator('#connect').click()
    const send=async scenario=>{
      await page.evaluate(s=>{window.scenario=s;window.chainCheck=window.accountCheck=0},scenario)
      await page.locator('#send').click()
    }
    const marker=()=>page.evaluate(()=>localStorage.getItem('collect:sent:test0001'))
    for(const scenario of ['switch','account','reject']){
      await send(scenario)
      await page.locator('#active').waitFor()
      assert.equal(await marker(),null)
      assert.equal(await page.evaluate(()=>window.sent),scenario==='reject'?1:0)
    }
    await send('timeout')
    await page.waitForFunction(()=>window.sent===2)
    assert.match(await marker(),/^waiting:/)
    await page.reload()
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('awaiting'))
    await hidden()
    for(const fallback of [false,true]){
      await page.evaluate(()=>localStorage.clear())
      await page.reload()
      await page.locator('#connect').click()
      await page.locator('#send').waitFor()
      await page.evaluate(disable=>{
        if(disable) Object.defineProperty(navigator,'locks',{value:undefined})
        document.querySelector('#send').click()
        document.querySelector('#send').click()
      },fallback)
      await page.locator('#receipt').waitFor()
      assert.equal(await page.evaluate(()=>window.sent),1)
      assert.equal(await marker(),'0x'+'a'.repeat(64))
      await hidden()
    }
    await page.evaluate(()=>localStorage.clear())
    await page.reload()
    await page.locator('#connect').click()
    await page.locator('#send').waitFor()
    const second=await page.context().newPage()
    await second.route('**/*',route=>route.fulfill({body:'Same shop',contentType:'text/html'}))
    await second.goto('https://shop.example/other')
    await page.bringToFront()
    await second.evaluate(()=>localStorage.setItem('collect:sent:test0001','waiting'))
    await page.waitForFunction(()=>document.querySelector('#state').textContent.includes('awaiting'))
    await hidden()
    await second.evaluate(()=>localStorage.removeItem('collect:sent:test0001'))
    await second.close()
    await page.locator('#send').waitFor()
    state='test_paid'
    await send('stale')
    await page.locator('#done').waitFor()
    assert.equal(await page.evaluate(()=>window.sent),0)
    assert.equal(await marker(),null)
    assert.deepEqual(errors,[])
    console.log('Browser checkout tests passed')
  } finally {
    await browser.close()
  }
}
run().catch(error=>{console.error(error);process.exitCode=1})
