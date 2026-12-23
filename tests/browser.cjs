/**
 * @package paygw_stapleport
 * @copyright 2026 ZWJKFLC
 * @license https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
const assert = require('node:assert/strict')
const path = require('node:path')
const {chromium} = require('playwright-core')

async function run() {
  const browser = await chromium.launch({executablePath:process.env.BROWSER_BIN, headless:true})
  try {
    const context = await browser.newContext()
    const page = await context.newPage()
    page.setDefaultTimeout(4000)
    const checkout = path.resolve(__dirname, '../checkout.html')
    const invoice = {
      id:'test0001', amount:'1.00', address:'0x'+'2'.repeat(40), chainId:78756, symbol:'USDSP',
      token:'0x'+'0'.repeat(40), expiresAt:Date.now()+60000
    }
    let state='pending'
    const errors=[]
    page.on('pageerror',error=>errors.push(error))
    await page.addInitScript(()=>{
      window.copies=[]
      window.mode='ok'
      window.calls=0
      window.accounts=0
      window.chain=0
      window.ethereum={async request({method}) {
        const address='0x'+'1'.repeat(40)
        if (method==='eth_requestAccounts') return [address]
        if (method==='eth_accounts') {
          window.accounts++
          return window.mode==='account' && window.accounts===2?[]:[address]
        }
        if (method==='eth_chainId') {
          window.chain++
          return window.mode==='chain' && window.chain===2?'0x38':'0x133a4'
        }
        if (method==='eth_sendTransaction') {
          window.calls++
          if (window.mode==='reject') throw {code:4001}
          if (window.mode==='timeout') throw Error('Timed out')
          if (window.mode==='bad') return '0x'
          return '0x'+'e'.repeat(64)
        }
        throw Error('Unexpected request')
      }}
      Object.defineProperty(navigator,'clipboard',{value:{writeText:value=>window.copies.push(value)}})
    })
    await page.route('**/*',async route=>{
      const url=new URL(route.request().url())
      if (url.origin!=='https://shop.example') return route.abort()
      if (route.request().isNavigationRequest()) return route.fulfill({path:checkout,contentType:'text/html'})
      if (!url.searchParams.has('status') || state==='error') return route.fulfill({status:409})
      await route.fulfill({json:{state,back:'/course/view.php?id=1',rate:'USD',invoice:{...invoice,address:state==='pending'?invoice.address:null}}})
    })
    const hidden=async()=>{
      assert.equal(await page.locator('#active').isVisible(),false)
      assert.equal(await page.locator('#address').textContent(),'')
      assert.equal(await page.locator('#scan').getAttribute('href'),null)
      assert.equal(await page.locator('#qr').getAttribute('src'),null)
    }
    await page.goto('https://shop.example/?sp_order=1&attempt='+'f'.repeat(48))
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
    const key='collect:sent:'+invoice.id
    const ready=async mode=>{
      await page.evaluate(key=>localStorage.removeItem(key),key)
      await page.reload()
      await page.locator('#connect').click()
      await page.evaluate(m=>window.mode=m,mode)
      await page.locator('#send').waitFor()
    }
    for (const mode of ['chain','account','reject']) {
      await ready(mode)
      await page.locator('#send').click()
      await page.waitForFunction(()=>document.getElementById('message').textContent.includes('Could not complete'))
      await page.locator('#active').waitFor()
      assert.equal(await page.evaluate(key=>localStorage.getItem(key),key),null)
      assert.equal(await page.evaluate(()=>window.calls),mode==='reject'?1:0)
      await page.evaluate(()=>window.mode='ok')
      await page.locator('#send').click()
      await page.locator('#receipt').waitFor()
      assert.equal(await page.evaluate(key=>localStorage.getItem(key),key),'0x'+'e'.repeat(64))
      await hidden()
    }
    for (const mode of ['timeout','bad']) {
      await ready(mode)
      await page.locator('#send').click()
      await page.waitForFunction(()=>document.getElementById('message').textContent.includes('Check the transaction'))
      assert.equal(await page.evaluate(()=>window.calls),1)
      assert.match(await page.evaluate(key=>localStorage.getItem(key),key),/^waiting:/)
      await page.reload()
      await page.waitForFunction(()=>document.getElementById('state').textContent.includes('Do not resend'))
      await hidden()
    }
    await ready('ok')
    const peer=await page.context().newPage()
    await peer.goto('about:blank')
    await peer.route('https://shop.example/**',route=>route.fulfill({body:'<title>peer</title>',contentType:'text/html'}))
    await peer.goto('https://shop.example/peer')
    await peer.evaluate(key=>new Promise(done=>{
      navigator.locks.request(key,()=>new Promise(release=>{window.release=release;done()}))
    }),key)
    await page.locator('#send').click()
    await page.waitForFunction(()=>document.getElementById('message').textContent.includes('Could not complete'))
    assert.equal(await page.evaluate(()=>window.calls),0)
    await peer.evaluate(key=>{localStorage.setItem(key,'waiting'); window.release()},key)
    await page.waitForFunction(()=>document.getElementById('state').textContent.includes('Do not resend'))
    await hidden()
    await peer.close()
    await ready('ok')
    state='paid'
    await page.locator('#send').click()
    await page.locator('#done').waitFor()
    assert.equal(await page.evaluate(()=>window.calls),0)
    await hidden()
    assert.deepEqual(errors,[])
    console.log('Browser checkout tests passed')
  } finally {
    await browser.close()
  }
}
run().catch(error=>{console.error(error);process.exitCode=1})
