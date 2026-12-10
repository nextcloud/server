const n=document.body,o=document.querySelector("footer");let t=o?.offsetHeight;const b=r=>{for(const s of r){const e=s.borderBoxSize[0].blockSize;if(e===t)return;t=e,n.style.setProperty("--footer-height",`${e}px`)}};o&&new ResizeObserver(b).observe(o,{box:"border-box"});
//# sourceMappingURL=core-public.mjs.map
