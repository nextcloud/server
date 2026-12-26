import{g as S,a as j}from"./pencil-outline-CzlDGbno.chunk.mjs";import{o as P}from"./_plugin-vue_export-helper-CjvMIbWL.chunk.mjs";window._nc_files_scope??={},window._nc_files_scope.v4_0??={};var t=window._nc_files_scope.v4_0,a=S().setApp("@nextcloud/files").detectUser().build(),k=["d:getcontentlength","d:getcontenttype","d:getetag","d:getlastmodified","d:creationdate","d:displayname","d:quota-available-bytes","d:resourcetype","nc:has-preview","nc:is-encrypted","nc:mount-type","oc:comments-unread","oc:favorite","oc:fileid","oc:owner-display-name","oc:owner-id","oc:permissions","oc:size","nc:upload_time"],N={d:"DAV:",nc:"http://nextcloud.org/ns",oc:"http://owncloud.org/ns",ocs:"http://open-collaboration-services.org/ns"};function Y(e,r={nc:"http://nextcloud.org/ns"}){t.davNamespaces??={...N},t.davProperties??=[...k];const i={...t.davNamespaces,...r};return t.davProperties.find(n=>n===e)?(a.warn(`${e} already registered`,{prop:e}),!1):e.startsWith("<")||e.split(":").length!==2?(a.error(`${e} is not valid. See example: 'oc:fileid'`,{prop:e}),!1):i[e.split(":")[0]]?(t.davProperties.push(e),t.davNamespaces=i,!0):(a.error(`${e} namespace unknown`,{prop:e,namespaces:i}),!1)}function b(){return t.davProperties??=[...k],t.davProperties.map(e=>`<${e} />`).join(" ")}function x(){return t.davNamespaces??={...N},Object.keys(t.davNamespaces).map(e=>`xmlns:${e}="${t.davNamespaces?.[e]}"`).join(" ")}function Z(){return`<?xml version="1.0"?>
		<d:propfind ${x()}>
			<d:prop>
				${b()}
			</d:prop>
		</d:propfind>`}function ee(){return`<?xml version="1.0"?>
		<oc:filter-files ${x()}>
			<d:prop>
				${b()}
			</d:prop>
			<oc:filter-rules>
				<oc:favorite>1</oc:favorite>
			</oc:filter-rules>
		</oc:filter-files>`}function te(e,r=100){const i=P(),n=i.dav?.search_supports_upload_time,s=i.dav?.search_supports_last_activity?"<nc:last_activity/>":"<d:getlastmodified/>";return`<?xml version="1.0" encoding="UTF-8"?>
<d:searchrequest ${x()}
	xmlns:ns="https://github.com/icewind1991/SearchDAV/ns">
	<d:basicsearch>
		<d:select>
			<d:prop>
				${b()}
			</d:prop>
		</d:select>
		<d:from>
			<d:scope>
				<d:href>/files/${j()?.uid}/</d:href>
				<d:depth>infinity</d:depth>
			</d:scope>
		</d:from>
		<d:where>
			<d:and>
				<d:or>
					<d:not>
						<d:eq>
							<d:prop>
								<d:getcontenttype/>
							</d:prop>
							<d:literal>httpd/unix-directory</d:literal>
						</d:eq>
					</d:not>
					<d:eq>
						<d:prop>
							<oc:size/>
						</d:prop>
						<d:literal>0</d:literal>
					</d:eq>
				</d:or>
				${n?`
						<d:or>
							<d:gt>
								<d:prop>
									<d:getlastmodified/>
								</d:prop>
								<d:literal>${e}</d:literal>
							</d:gt>
							<d:gt>
								<d:prop>
									<nc:upload_time/>
								</d:prop>
								<d:literal>${e}</d:literal>
							</d:gt>
						</d:or>
				`:`
					<d:gt>
						<d:prop>
							<d:getlastmodified/>
						</d:prop>
						<d:literal>${e}</d:literal>
					</d:gt>
				`}
			</d:and>
		</d:where>
		<d:orderby>
			<d:order>
				<d:prop>
					${s}
				</d:prop>
				<d:descending/>
			</d:order>
		</d:orderby>
		<d:limit>
			<d:nresults>${r}</d:nresults>
			<ns:firstresult>0</ns:firstresult>
		</d:limit>
	</d:basicsearch>
</d:searchrequest>`}var D=class extends EventTarget{dispatchTypedEvent(e,r){return super.dispatchEvent(r)}},C=class extends D{};function p(){return t.registry??=new C,t.registry}function re(){return p()}var O=Object.freeze({DEFAULT:"default",HIDDEN:"hidden"});function ie(e){if(U(e),t.fileActions??=new Map,t.fileActions.has(e.id)){a.error(`FileAction ${e.id} already registered`,{action:e});return}t.fileActions.set(e.id,e),p().dispatchTypedEvent("register:action",new CustomEvent("register:action",{detail:e}))}function ne(){return t.fileActions?[...t.fileActions.values()]:[]}function U(e){if(!e.id||typeof e.id!="string")throw new Error("Invalid id");if(!e.displayName||typeof e.displayName!="function")throw new Error("Invalid displayName function");if("title"in e&&typeof e.title!="function")throw new Error("Invalid title function");if(!e.iconSvgInline||typeof e.iconSvgInline!="function")throw new Error("Invalid iconSvgInline function");if(!e.exec||typeof e.exec!="function")throw new Error("Invalid exec function");if("enabled"in e&&typeof e.enabled!="function")throw new Error("Invalid enabled function");if("execBatch"in e&&typeof e.execBatch!="function")throw new Error("Invalid execBatch function");if("order"in e&&typeof e.order!="number")throw new Error("Invalid order");if(e.destructive!==void 0&&typeof e.destructive!="boolean")throw new Error("Invalid destructive flag");if("parent"in e&&typeof e.parent!="string")throw new Error("Invalid parent");if(e.default&&!Object.values(O).includes(e.default))throw new Error("Invalid default");if("inline"in e&&typeof e.inline!="function")throw new Error("Invalid inline function");if("renderInline"in e&&typeof e.renderInline!="function")throw new Error("Invalid renderInline function");if("hotkey"in e&&e.hotkey!==void 0){if(typeof e.hotkey!="object")throw new Error("Invalid hotkey configuration");if(typeof e.hotkey.key!="string"||!e.hotkey.key)throw new Error("Missing or invalid hotkey key");if(typeof e.hotkey.description!="string"||!e.hotkey.description)throw new Error("Missing or invalid hotkey description")}}function oe(e){if(z(e),t.fileListActions??=new Map,t.fileListActions.has(e.id)){a.error(`FileListAction with id "${e.id}" is already registered`,{action:e});return}t.fileListActions.set(e.id,e),p().dispatchTypedEvent("register:listAction",new CustomEvent("register:listAction",{detail:e}))}function de(){return t.fileListActions?[...t.fileListActions.values()]:[]}function z(e){if(!e.id||typeof e.id!="string")throw new Error("Invalid id");if(!e.displayName||typeof e.displayName!="function")throw new Error("Invalid displayName function");if("iconSvgInline"in e&&typeof e.iconSvgInline!="function")throw new Error("Invalid iconSvgInline function");if("order"in e&&typeof e.order!="number")throw new Error("Invalid order");if("enabled"in e&&typeof e.enabled!="function")throw new Error("Invalid enabled function");if(!e.exec||typeof e.exec!="function")throw new Error("Invalid exec function")}function se(e){if(t.fileListFilters??=new Map,t.fileListFilters.has(e.id))throw new Error(`File list filter "${e.id}" already registered`);t.fileListFilters.set(e.id,e),p().dispatchTypedEvent("register:listFilter",new CustomEvent("register:listFilter",{detail:e}))}function ae(){return t.fileListFilters?[...t.fileListFilters.values()]:[]}function le(e){if(B(e),t.fileListHeaders??=new Map,t.fileListHeaders.has(e.id)){a.error(`Header ${e.id} already registered`,{header:e});return}t.fileListHeaders.set(e.id,e),p().dispatchTypedEvent("register:listHeader",new CustomEvent("register:listHeader",{detail:e}))}function ce(){return t.fileListHeaders?[...t.fileListHeaders.values()]:[]}function B(e){if(!e.id||!e.render||!e.updated)throw new Error("Invalid header: id, render and updated are required");if(typeof e.id!="string")throw new Error("Invalid id property");if(e.enabled!==void 0&&typeof e.enabled!="function")throw new Error("Invalid enabled property");if(e.render&&typeof e.render!="function")throw new Error("Invalid render property");if(e.updated&&typeof e.updated!="function")throw new Error("Invalid updated property")}var V=["0","1","2","3","4","5","6","7","8","9","A","B","C","D","E","F","G","H","I","J","K","L","M","N","O","P","Q","R","S","T","U","V","W","X","Y","Z","a","b","c","d","e","f","g","h","i","j","k","l","m","n","o","p","q","r","s","t","u","v","w","x","y","z","#","$","%","*","+",",","-",".",":",";","=","?","@","[","]","^","_","{","|","}","~"],f=e=>{let r=0;for(let i=0;i<e.length;i++){let n=e[i],s=V.indexOf(n);r=r*83+s}return r},m=e=>{let r=e/255;return r<=.04045?r/12.92:Math.pow((r+.055)/1.055,2.4)},E=e=>{let r=Math.max(0,Math.min(1,e));return r<=.0031308?Math.trunc(r*12.92*255+.5):Math.trunc((1.055*Math.pow(r,.4166666666666667)-.055)*255+.5)},W=e=>e<0?-1:1,I=(e,r)=>W(e)*Math.pow(Math.abs(e),r),L=class extends Error{constructor(e){super(e),this.name="ValidationError",this.message=e}},G=e=>{if(!e||e.length<6)throw new L("The blurhash string must be at least 6 characters");let r=f(e[0]),i=Math.floor(r/9)+1,n=r%9+1;if(e.length!==4+2*n*i)throw new L(`blurhash length mismatch: length is ${e.length} but it should be ${4+2*n*i}`)},J=e=>{let r=e>>16,i=e>>8&255,n=e&255;return[m(r),m(i),m(n)]},K=(e,r)=>{let i=Math.floor(e/361),n=Math.floor(e/19)%19,s=e%19;return[I((i-9)/9,2)*r,I((n-9)/9,2)*r,I((s-9)/9,2)*r]},Q=(e,r,i,n)=>{G(e),n=n|1;let s=f(e[0]),$=Math.floor(s/9)+1,v=s%9+1,F=(f(e[1])+1)/166,u=new Array(v*$);for(let o=0;o<u.length;o++)if(o===0){let d=f(e.substring(2,6));u[o]=J(d)}else{let d=f(e.substring(4+o*2,6+o*2));u[o]=K(d,F*n)}let l=r*4,c=new Uint8ClampedArray(l*i);for(let o=0;o<i;o++)for(let d=0;d<r;d++){let M=0,A=0,_=0;for(let h=0;h<$;h++)for(let w=0;w<v;w++){let y=Math.cos(Math.PI*d*w/r)*Math.cos(Math.PI*o*h/i),g=u[w+h*v];M+=g[0]*y,A+=g[1]*y,_+=g[2]*y}let q=E(M),H=E(A),T=E(_);c[4*d+0+o*l]=q,c[4*d+1+o*l]=H,c[4*d+2+o*l]=T,c[4*d+3+o*l]=255}return c},fe=Q;export{O as D,x as a,b,oe as c,ne as d,re as e,se as f,Z as g,Y as h,le as i,D as j,te as k,a as l,fe as m,de as n,ee as o,N as p,k as q,ie as r,t as s,ae as t,ce as u};
//# sourceMappingURL=index-PreZTOgA.chunk.mjs.map
