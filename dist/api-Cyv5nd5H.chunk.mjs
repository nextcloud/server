import{c as y}from"./index-aaZtGzHc.chunk.mjs";import{g as f,f as d,c as h}from"./_plugin-vue_export-helper-VoL_42D7.chunk.mjs";import{t as o,e as p}from"./translation-DoG5ZELJ-RSDQdoto.chunk.mjs";import{c as b}from"./index-Ue2wx8UU.chunk.mjs";import{g as x}from"./dav-CeKjnZJS.chunk.mjs";const r=f().setApp("systemtags").detectUser().build(),V={userVisible:!0,userAssignable:!0,canAssign:!0},w=Object.freeze({"display-name":"displayName","user-visible":"userVisible","user-assignable":"userAssignable","can-assign":"canAssign"});function l(t){return t.map(({props:s})=>Object.fromEntries(Object.entries(s).map(([e,a])=>(e=w[e]??e,a=e==="displayName"?String(a):a,[e,a]))))}function v(t){const s=t.indexOf("?");s>0&&(t=t.substring(0,s));const e=t.split("/");let a;do a=e[e.length-1],e.pop();while(!a&&e.length>0);return Number(a)}function A(t){if("name"in t&&!("displayName"in t))return{...t};const s={...t};return s.name=s.displayName,delete s.displayName,s}function N(t){const s=t.attributes?.["system-tags"]?.["system-tag"];return s===void 0?[]:[s].flat().map(e=>typeof e=="string"?e:e.text)}function P(t,s){t.attributes["system-tags"]={"system-tag":s},d("files:node:updated",t)}const n=x(),m=`<?xml version="1.0"?>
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
</d:propfind>`;async function D(){const t="/systemtags";try{const{data:s}=await n.getDirectoryContents(t,{data:m,details:!0,glob:"/systemtags/*"});return l(s)}catch(s){throw r.error(o("systemtags","Failed to load tags"),{error:s}),new Error(o("systemtags","Failed to load tags"),{cause:s})}}async function C(t){const s="/systemtags/"+t;try{const{data:e}=await n.stat(s,{data:m,details:!0});return l([e])[0]}catch(e){throw r.error(o("systemtags","Failed to load tag"),{error:e}),new Error(o("systemtags","Failed to load tag"),{cause:e})}}async function R(t){const s="/systemtags",e=A(t);try{const{headers:a}=await n.customRequest(s,{method:"POST",data:e}),i=a.get("content-location");if(i)return d("systemtags:tag:created",t),v(i);throw r.error(o("systemtags",'Missing "Content-Location" header')),new Error(o("systemtags",'Missing "Content-Location" header'))}catch(a){throw a?.response?.status===409?(r.error(o("systemtags","A tag with the same name already exists"),{error:a}),new Error(o("systemtags","A tag with the same name already exists"),{cause:a})):(r.error(o("systemtags","Failed to create tag"),{error:a}),new Error(o("systemtags","Failed to create tag"),{cause:a}))}}async function T(t){const s="/systemtags/"+t.id,e=`<?xml version="1.0"?>
	<d:propertyupdate xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns" xmlns:nc="http://nextcloud.org/ns">
		<d:set>
			<d:prop>
				<oc:display-name>${p(t.displayName)}</oc:display-name>
				<oc:user-visible>${t.userVisible}</oc:user-visible>
				<oc:user-assignable>${t.userAssignable}</oc:user-assignable>
				<nc:color>${t.color?p(t.color):null}</nc:color>
			</d:prop>
		</d:set>
	</d:propertyupdate>`;try{await n.customRequest(s,{method:"PROPPATCH",data:e}),d("systemtags:tag:updated",t)}catch(a){throw r.error(o("systemtags","Failed to update tag"),{error:a}),new Error(o("systemtags","Failed to update tag"),{cause:a})}}async function _(t){const s="/systemtags/"+t.id;try{await n.deleteFile(s),d("systemtags:tag:deleted",t)}catch(e){throw r.error(o("systemtags","Failed to delete tag"),{error:e}),new Error(o("systemtags","Failed to delete tag"),{cause:e})}}async function q(t,s){const e=`/systemtags/${t.id}/${s}`,a=await n.stat(e,{data:`<?xml version="1.0"?>
	<d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns">
		<d:prop>
			<nc:object-ids />
			<d:getetag />
		</d:prop>
	</d:propfind>`,details:!0}),i=a?.data?.props?.getetag||'""',c=Object.values(a?.data?.props?.["object-ids"]||[]).flat();return{etag:i,objects:c}}async function L(t,s,e,a=""){const i=`/systemtags/${t.id}/${s}`;let c=`<?xml version="1.0"?>
	<d:propertyupdate xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns">
		<d:set>
			<d:prop>
				<nc:object-ids>${e.map(({id:g,type:u})=>`<nc:object-id><nc:id>${g}</nc:id><nc:type>${u}</nc:type></nc:object-id>`).join("")}</nc:object-ids>
			</d:prop>
		</d:set>
	</d:propertyupdate>`;e.length===0&&(c=`<?xml version="1.0"?>
		<d:propertyupdate xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns">
			<d:remove>
				<d:prop>
					<nc:object-ids />
				</d:prop>
			</d:remove>
		</d:propertyupdate>`),await n.customRequest(i,{method:"PROPPATCH",data:c,headers:{"if-match":a}})}async function k(t){const s=t?"1":"0",e=h("/apps/provisioning_api/api/v1/config/apps/{appId}/{key}",{appId:"systemtags",key:"restrict_creation_to_admin"});await b();const{data:a}=await y.post(e,{value:s});return a}export{_ as a,k as b,R as c,V as d,N as e,D as f,q as g,P as h,C as i,r as l,L as s,T as u};
//# sourceMappingURL=api-Cyv5nd5H.chunk.mjs.map
