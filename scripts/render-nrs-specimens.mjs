import { spawnSync } from 'node:child_process'
import { readFile,writeFile,mkdtemp,rm,copyFile,mkdir } from 'node:fs/promises'
import { createHash } from 'node:crypto'
import path from 'node:path'
import { fileURLToPath,pathToFileURL } from 'node:url'
import { build } from 'esbuild'
import {readEvidence,sha256} from '../../frontend/scripts/nrs-evidence-bundle.mjs'
const dir=path.dirname(fileURLToPath(import.meta.url)), root=path.resolve(dir,'../..'), docs=path.join(root,'frontend/public/docs'), out=path.join(docs,'samples')
const hash=b=>createHash('sha256').update(b).digest('hex')
function run(bin,args){const r=spawnSync(bin,args,{encoding:'utf8'});if(r.error||r.status!==0)throw Error(`${bin}: ${r.error||r.stderr}`);return r.stdout.trim()}
const flag=process.argv.find(a=>a.startsWith('--evidence=')); if(!flag)throw Error('Use --evidence=<private export folder>; publication without accepted sandbox evidence is disabled.')
const {docs: records, resources}=await readEvidence(path.resolve(flag.slice(11)))
const noPng=process.argv.includes('--no-png')
const work=await mkdtemp(path.join(dir,'.specimens-'))
try {
 const bundle=path.join(work,'renderer.mjs')
 await build({entryPoints:[path.join(dir,'nrsSpecimenRendererEntry.jsx')],bundle:true,platform:'node',format:'esm',packages:'external',jsx:'automatic',outfile:bundle,plugins:[{name:'font-path',setup(b){b.onResolve({filter:/\.ttf$/},a=>({path:path.resolve(a.resolveDir,a.path),namespace:'font'}));b.onLoad({filter:/.*/,namespace:'font'},a=>({contents:`export default ${JSON.stringify(a.path)}`,loader:'js'}))}}]})
 const {renderWireSpecimen}=await import(pathToFileURL(bundle).href)
 const items=[];await mkdir(out,{recursive:true})
 for(const {scenario,p,e,item} of records){
  const base=`digitalinvoice-${scenario}-sandbox-v1.3`, pdf=`${base}.pdf`,preview=noPng?null:`${base}.png`
  const bytes=Buffer.from(await (await renderWireSpecimen(p,e.qr_payload,resources,e)).arrayBuffer());await writeFile(path.join(work,pdf),bytes)
  // PyMuPDF supports Windows and does not require Poppler.
  // Use 360 DPI: dense encrypted QR previews can fail to decode at 200 DPI.
  // The unchanged verifier must still decode the exact signed payload from both assets.
  run(process.env.PYTHON_BIN||'python',['-c', 'import pymupdf,sys; d=pymupdf.open(sys.argv[1]); assert len(d)==1, "Invoice must fit one page"; d[0].get_pixmap(dpi=360,alpha=False).save(sys.argv[2]) if sys.argv[2] else None',path.join(work,pdf),preview?path.join(work,preview):''])
  items.push({scenario,title:scenario,irn:p.irn,pdf,preview,pdfSha256:sha256(bytes),previewSha256:preview?sha256(await readFile(path.join(work,preview))):null,payloadFile:`digitalinvoice-${scenario}-v1.3.json`,payloadSha256:item.payload_sha256,evidenceSha256:item.evidence_sha256,qrPayload:e.qr_payload,qrPresent:true,nrsSandboxSigned:true,environment:'sandbox',nrsIssued:false,renderedBy:'admin/src/components/documents/pdf.jsx'})
 }
 await writeFile(path.join(work,'samples-manifest.json'),JSON.stringify({environment:'sandbox',nrsIssued:false,items}))
 run(process.env.PYTHON_BIN||'python',[path.join(root,'frontend/scripts/verify-nrs-qr-specimens.py'),work])
 for(const item of items)for(const file of [item.pdf,item.preview].filter(Boolean))await copyFile(path.join(work,file),path.join(out,file))
 if(noPng)for(const item of items)await rm(path.join(out,item.pdf.replace(/\.pdf$/,'.png')),{force:true})
 await writeFile(path.join(out,'samples-manifest.json'),JSON.stringify({environment:'sandbox',nrsIssued:false,items},null,2)+'\n')
 console.log('Six sandbox evidence PDFs rendered. Publication still requires evidence validation.')
} finally {await rm(work,{recursive:true,force:true})}
