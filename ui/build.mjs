import {build} from 'esbuild'
import {readFile,writeFile} from 'node:fs/promises'
import {createHash} from 'node:crypto'
const {outputFiles} = await build({entryPoints:['app.js'],bundle:true,platform:'browser',minify:true,
  legalComments:'inline', write:false})
const js=outputFiles[0].text
const css=await readFile('checkout.css','utf8')
const hash=s=>"'sha256-"+createHash('sha256').update(s).digest('base64')+"'"
if (/<\/script/i.test(js) || /<\/style/i.test(css)) throw Error('Unsafe inline content')
const html=(await readFile('index.html','utf8'))
  .replace("script-src 'self'; style-src 'self'",'script-src '+hash(js)+'; style-src '+hash(css))
  .replace('<link rel="stylesheet" href="./checkout.css">',()=>'<style>'+css+'</style>')
  .replace('<script defer src="./checkout.js"></script>','')
  .replace('</body>',()=>'<script>'+js+'</script></body>')
await writeFile('../stapleport/checkout.html',html)
