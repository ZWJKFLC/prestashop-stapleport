const assert = require('node:assert/strict')
const path = require('node:path')
const {chromium} = require('playwright-core')

async function run() {
  const browser = await chromium.launch({executablePath:process.env.BROWSER_BIN, headless:true})
  try {
    const page = await browser.newPage()
    page.setDefaultTimeout(4000)
    const checkout = path.resolve(__dirname, '../stapleport/checkout.html')
    const invoice = {
      id:'test0001', amount:'1.00', address:'0x'+'2'.repeat(40), chainId:78756, symbol:'USDSP',
      token:'0x'+'0'.repeat(40), expiresAt:Date.now()+60000
    }
    let state='pending'
    const errors=[]
    page.on('pageerror',error=>errors.push(error))
    await page.addInitScript(()=>{
      window.copies=[]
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
    assert.deepEqual(errors,[])
    console.log('Browser checkout tests passed')
  } finally {
    await browser.close()
  }
}
run().catch(error=>{console.error(error);process.exitCode=1})
