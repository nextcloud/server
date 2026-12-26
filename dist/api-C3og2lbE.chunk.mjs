import{c as y}from"./mediaPreloader-DIGeXuRk.chunk.mjs";import{e as c}from"./index-CRGCPTaY.chunk.mjs";import{t as o,e as p}from"./fileSize-smp8vUHY.chunk.mjs";import{c as f}from"./index-CMphyncQ.chunk.mjs";import{e as h}from"./_plugin-vue_export-helper-CjvMIbWL.chunk.mjs";import{g as b}from"./pencil-outline-CzlDGbno.chunk.mjs";import{c as x}from"./dav-DKQDkR3Q.chunk.mjs";const r=b().setApp("systemtags").detectUser().build(),D={userVisible:!0,userAssignable:!0,canAssign:!0},w=Object.freeze({"display-name":"displayName","user-visible":"userVisible","user-assignable":"userAssignable","can-assign":"canAssign"});function l(t){return t.map(({props:e})=>Object.fromEntries(Object.entries(e).map(([s,a])=>(s=w[s]??s,a=s==="displayName"||s==="id"?String(a):a,[s,a]))))}function v(t){const e=t.indexOf("?");e>0&&(t=t.substring(0,e));const s=t.split("/");let a;do a=s[s.length-1],s.pop();while(!a&&s.length>0);return a}function A(t){if("name"in t&&!("displayName"in t))return{...t};const e={...t};return e.name=e.displayName,delete e.displayName,e}function N(t){const e=t.attributes?.["system-tags"]?.["system-tag"];return e===void 0?[]:[e].flat().map(s=>typeof s=="string"?s:s.text)}function C(t,e){t.attributes["system-tags"]={"system-tag":e},c("files:node:updated",t)}const n=x(),m=`<?xml version="1.0"?>
<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">
	<d:prop>
		<oc:id />
		<oc:display-name />
		<oc:user-visible />
		<oc:user-assignable />
		<oc:can-assign />
		<d:getetag />
		<nc:color />
	</d:prop>
</d:propfind>`;async function R(){const t="/systemtags";try{const{data:e}=await n.getDirectoryContents(t,{data:m,details:!0,glob:"/systemtags/*"});return l(e)}catch(e){throw r.error(o("systemtags","Failed to load tags"),{error:e}),new Error(o("systemtags","Failed to load tags"),{cause:e})}}async function T(t){const e="/systemtags/"+t;try{const{data:s}=await n.stat(e,{data:m,details:!0});return l([s])[0]}catch(s){throw r.error(o("systemtags","Failed to load tag"),{error:s}),new Error(o("systemtags","Failed to load tag"),{cause:s})}}async function _(t){const e="/systemtags",s=A(t);try{const{headers:a}=await n.customRequest(e,{method:"POST",data:s}),i=a.get("content-location");if(i)return c("systemtags:tag:created",t),v(i);throw r.error(o("systemtags",'Missing "Content-Location" header')),new Error(o("systemtags",'Missing "Content-Location" header'))}catch(a){throw a?.response?.status===409?(r.error(o("systemtags","A tag with the same name already exists"),{error:a}),new Error(o("systemtags","A tag with the same name already exists"),{cause:a})):(r.error(o("systemtags","Failed to create tag"),{error:a}),new Error(o("systemtags","Failed to create tag"),{cause:a}))}}async function q(t){const e="/systemtags/"+t.id,s=`<?xml version="1.0"?>
	<d:propertyupdate xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">
		<d:set>
			<d:prop>
				<oc:display-name>${p(t.displayName)}</oc:display-name>
				<oc:user-visible>${t.userVisible}</oc:user-visible>
				<oc:user-assignable>${t.userAssignable}</oc:user-assignable>
				<nc:color>${t.color?p(t.color):null}</nc:color>
			</d:prop>
		</d:set>
	</d:propertyupdate>`;try{await n.customRequest(e,{method:"PROPPATCH",data:s}),c("systemtags:tag:updated",t)}catch(a){throw r.error(o("systemtags","Failed to update tag"),{error:a}),new Error(o("systemtags","Failed to update tag"),{cause:a})}}async function L(t){const e="/systemtags/"+t.id;try{await n.deleteFile(e),c("systemtags:tag:deleted",t)}catch(s){throw r.error(o("systemtags","Failed to delete tag"),{error:s}),new Error(o("systemtags","Failed to delete tag"),{cause:s})}}async function k(t,e){const s=`/systemtags/${t.id}/${e}`,a=await n.stat(s,{data:`<?xml version="1.0"?>
	<d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns">
		<d:prop>
			<nc:object-ids />
			<d:getetag />
		</d:prop>
	</d:propfind>`,details:!0}),i=a?.data?.props?.getetag||'""',d=Object.values(a?.data?.props?.["object-ids"]||[]).flat();return{etag:i,objects:d}}async function H(t,e,s,a=""){const i=`/systemtags/${t.id}/${e}`;let d=`<?xml version="1.0"?>
	<d:propertyupdate xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns">
		<d:set>
			<d:prop>
				<nc:object-ids>${s.map(({id:g,type:u})=>`<nc:object-id><nc:id>${g}</nc:id><nc:type>${u}</nc:type></nc:object-id>`).join("")}</nc:object-ids>
			</d:prop>
		</d:set>
	</d:propertyupdate>`;s.length===0&&(d=`<?xml version="1.0"?>
		<d:propertyupdate xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns">
			<d:remove>
				<d:prop>
					<nc:object-ids />
				</d:prop>
			</d:remove>
		</d:propertyupdate>`),await n.customRequest(i,{method:"PROPPATCH",data:d,headers:{"if-match":a}})}async function I(t){const e=t?"1":"0",s=h("/apps/provisioning_api/api/v1/config/apps/{appId}/{key}",{appId:"systemtags",key:"restrict_creation_to_admin"});await f();const{data:a}=await y.post(s,{value:e});return a}export{L as a,I as b,_ as c,D as d,k as e,R as f,N as g,C as h,T as i,r as l,H as s,q as u};
//# sourceMappingURL=api-C3og2lbE.chunk.mjs.map
