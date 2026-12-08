import{g as p,a as f}from"./tr-DR2JizYU.chunk.mjs";import{o as F}from"./sv-CopidpsJ.chunk.mjs";window._nc_files_scope??={},window._nc_files_scope.v4_0??={};const e=window._nc_files_scope.v4_0,t=p().setApp("@nextcloud/files").detectUser().build();var D=class extends EventTarget{dispatchTypedEvent(u,n){return super.dispatchEvent(n)}};class E extends D{}function r(){return e.registry??=new E,e.registry}function C(){return r()}const A=Object.freeze({DEFAULT:"default",HIDDEN:"hidden"});function x(u){if(g(u),e.fileActions??=new Map,e.fileActions.has(u.id)){t.error(`FileAction ${u.id} already registered`,{action:u});return}e.fileActions.set(u.id,u),r().dispatchTypedEvent("register:action",new CustomEvent("register:action",{detail:u}))}function S(){return e.fileActions?[...e.fileActions.values()]:[]}function g(u){if(!u.id||typeof u.id!="string")throw new Error("Invalid id");if(!u.displayName||typeof u.displayName!="function")throw new Error("Invalid displayName function");if("title"in u&&typeof u.title!="function")throw new Error("Invalid title function");if(!u.iconSvgInline||typeof u.iconSvgInline!="function")throw new Error("Invalid iconSvgInline function");if(!u.exec||typeof u.exec!="function")throw new Error("Invalid exec function");if("enabled"in u&&typeof u.enabled!="function")throw new Error("Invalid enabled function");if("execBatch"in u&&typeof u.execBatch!="function")throw new Error("Invalid execBatch function");if("order"in u&&typeof u.order!="number")throw new Error("Invalid order");if(u.destructive!==void 0&&typeof u.destructive!="boolean")throw new Error("Invalid destructive flag");if("parent"in u&&typeof u.parent!="string")throw new Error("Invalid parent");if(u.default&&!Object.values(A).includes(u.default))throw new Error("Invalid default");if("inline"in u&&typeof u.inline!="function")throw new Error("Invalid inline function");if("renderInline"in u&&typeof u.renderInline!="function")throw new Error("Invalid renderInline function");if("hotkey"in u&&u.hotkey!==void 0){if(typeof u.hotkey!="object")throw new Error("Invalid hotkey configuration");if(typeof u.hotkey.key!="string"||!u.hotkey.key)throw new Error("Missing or invalid hotkey key");if(typeof u.hotkey.description!="string"||!u.hotkey.description)throw new Error("Missing or invalid hotkey description")}}function I(u){if(y(u),e.fileListActions??=new Map,e.fileListActions.has(u.id)){t.error(`FileListAction with id "${u.id}" is already registered`,{action:u});return}e.fileListActions.set(u.id,u),r().dispatchTypedEvent("register:listAction",new CustomEvent("register:listAction",{detail:u}))}function _(){return e.fileListActions?[...e.fileListActions.values()]:[]}function y(u){if(!u.id||typeof u.id!="string")throw new Error("Invalid id");if(!u.displayName||typeof u.displayName!="function")throw new Error("Invalid displayName function");if("iconSvgInline"in u&&typeof u.iconSvgInline!="function")throw new Error("Invalid iconSvgInline function");if("order"in u&&typeof u.order!="number")throw new Error("Invalid order");if("enabled"in u&&typeof u.enabled!="function")throw new Error("Invalid enabled function");if(!u.exec||typeof u.exec!="function")throw new Error("Invalid exec function")}function $(u){if(B(u),e.fileListHeaders??=new Map,e.fileListHeaders.has(u.id)){t.error(`Header ${u.id} already registered`,{header:u});return}e.fileListHeaders.set(u.id,u),r().dispatchTypedEvent("register:listHeader",new CustomEvent("register:listHeader",{detail:u}))}function L(){return e.fileListHeaders?[...e.fileListHeaders.values()]:[]}function B(u){if(!u.id||!u.render||!u.updated)throw new Error("Invalid header: id, render and updated are required");if(typeof u.id!="string")throw new Error("Invalid id property");if(u.enabled!==void 0&&typeof u.enabled!="function")throw new Error("Invalid enabled property");if(u.render&&typeof u.render!="function")throw new Error("Invalid render property");if(u.updated&&typeof u.updated!="function")throw new Error("Invalid updated property")}function P(u){if(v(u),e.filesSidebarActions??=new Map,e.filesSidebarActions.has(u.id)){t.warn(`Sidebar action with id "${u.id}" already registered. Skipping.`);return}e.filesSidebarActions.set(u.id,u),t.debug(`New sidebar action with id "${u.id}" registered.`)}function N(){return e.filesSidebarActions?[...e.filesSidebarActions.values()]:[]}function v(u){if(typeof u!="object")throw new Error("Sidebar action is not an object");if(!u.id||typeof u.id!="string"||u.id!==CSS.escape(u.id))throw new Error("Sidebar actions need to have an id conforming to the HTML id attribute specifications");if(!u.displayName||typeof u.displayName!="function")throw new Error("Sidebar actions need to have a displayName function");if(!u.iconSvgInline||typeof u.iconSvgInline!="function")throw new Error("Sidebar actions need to have a iconSvgInline function");if(!u.enabled||typeof u.enabled!="function")throw new Error("Sidebar actions need to have an enabled function");if(!u.onClick||typeof u.onClick!="function")throw new Error("Sidebar actions need to have an onClick function")}const l=["d:getcontentlength","d:getcontenttype","d:getetag","d:getlastmodified","d:creationdate","d:displayname","d:quota-available-bytes","d:resourcetype","nc:has-preview","nc:is-encrypted","nc:mount-type","oc:comments-unread","oc:favorite","oc:fileid","oc:owner-display-name","oc:owner-id","oc:permissions","oc:size","nc:upload_time"],c={d:"DAV:",nc:"http://nextcloud.org/ns",oc:"http://owncloud.org/ns",ocs:"http://open-collaboration-services.org/ns"};function T(u,n={nc:"http://nextcloud.org/ns"}){e.davNamespaces??={...c},e.davProperties??=[...l];const i={...e.davNamespaces,...n};if(e.davProperties.find(a=>a===u))return t.warn(`${u} already registered`,{prop:u}),!1;if(u.startsWith("<")||u.split(":").length!==2)return t.error(`${u} is not valid. See example: 'oc:fileid'`,{prop:u}),!1;const o=u.split(":")[0];return i[o]?(e.davProperties.push(u),e.davNamespaces=i,!0):(t.error(`${u} namespace unknown`,{prop:u,namespaces:i}),!1)}function d(){return e.davProperties??=[...l],e.davProperties.map(u=>`<${u} />`).join(" ")}function s(){return e.davNamespaces??={...c},Object.keys(e.davNamespaces).map(u=>`xmlns:${u}="${e.davNamespaces?.[u]}"`).join(" ")}function M(){return`<?xml version="1.0"?>
		<d:propfind ${s()}>
			<d:prop>
				${d()}
			</d:prop>
		</d:propfind>`}function O(){return`<?xml version="1.0"?>
		<oc:filter-files ${s()}>
			<d:prop>
				${d()}
			</d:prop>
			<oc:filter-rules>
				<oc:favorite>1</oc:favorite>
			</oc:filter-rules>
		</oc:filter-files>`}function j(u,n=100){const i=F(),o=i.dav?.search_supports_upload_time,a=i.dav?.search_supports_last_activity?"<nc:last_activity/>":"<d:getlastmodified/>";return`<?xml version="1.0" encoding="UTF-8"?>
<d:searchrequest ${s()}
	xmlns:ns="https://github.com/icewind1991/SearchDAV/ns">
	<d:basicsearch>
		<d:select>
			<d:prop>
				${d()}
			</d:prop>
		</d:select>
		<d:from>
			<d:scope>
				<d:href>/files/${f()?.uid}/</d:href>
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
				${o?`
						<d:or>
							<d:gt>
								<d:prop>
									<d:getlastmodified/>
								</d:prop>
								<d:literal>${u}</d:literal>
							</d:gt>
							<d:gt>
								<d:prop>
									<nc:upload_time/>
								</d:prop>
								<d:literal>${u}</d:literal>
							</d:gt>
						</d:or>
				`:`
					<d:gt>
						<d:prop>
							<d:getlastmodified/>
						</d:prop>
						<d:literal>${u}</d:literal>
					</d:gt>
				`}
			</d:and>
		</d:where>
		<d:orderby>
			<d:order>
				<d:prop>
					${a}
				</d:prop>
				<d:descending/>
			</d:order>
		</d:orderby>
		<d:limit>
			<d:nresults>${n}</d:nresults>
			<ns:firstresult>0</ns:firstresult>
		</d:limit>
	</d:basicsearch>
</d:searchrequest>`}var w={buttons:{play:"Afspil",pause:"Pause",replay:"Afspil igen",mute:"Slå lyden fra",unmute:"Slå lyden til"},seek:{forward:"Spring {seconds} sekunder frem",backward:"Spring {seconds} sekunder tilbage"},fullscreen:{enter:"Fuld skærm",exit:"Afslut fuld skærm"},captions:{enable:"Aktivér undertekster",disable:"Deaktivér undertekster"},pip:{enter:"Billede i billede",exit:"Afslut billede i billede"},live:{playing:"Afspiller live",seekToEdge:"Gå til live",badge:"Live"},cast:{start:"Start cast",stop:"Stop cast",connecting:"Forbinder"},airplay:{start:"Start AirPlay",stop:"Stop AirPlay"},slider:{seek:"Spol"},time:{current:"Aktuel tid",duration:"Varighed",remaining:"Resterende tid",elapsedSuffix:"{duration} forløbet tid",durationSuffix:"{duration} varighed",remainingSuffix:"{duration} tilbage",showElapsed:"Vis forløbet tid, {duration}.",showDuration:"Vis varighed, {duration}.",showRemaining:"Vis resterende tid, {duration}.",toggleElapsed:"Skift mellem forløbet og resterende tid.",toggleDuration:"Skift mellem varighed og resterende tid.",position:"{current} af {duration}",unknown:"Mediet er ikke indlæst, tidspunktet er ukendt."},playback:{rate:"Afspilningshastighed {rate}"},volume:{mutedValue:"{percent}, lydløs",muted:"Lydløs",label:"Lydstyrke",value:"Lydstyrke {value}"},status:{captionsOn:"Undertekster til",captionsOff:"Undertekster fra",paused:"Pauseret",playing:"Afspiller",fullscreen:"Fuld skærm",pip:"Billede i billede",exitPip:"Billede i billede fra",seekedTo:"Sprunget til {time}"},container:{label:"Medieafspiller"},errors:{aborted:"Du stoppede afspilningen af mediet, før den var færdig.",network:"Mediet kunne ikke indlæses på grund af et netværks- eller serverproblem.",decode:"Mediet kunne ikke afspilles. Det er muligvis beskadiget, eller din browser understøtter ikke formatet.",source:"Mediet kunne ikke indlæses. Det er muligvis ikke tilgængeligt, eller din browser understøtter ikke formatet.",encrypted:"Mediet kunne ikke afspilles, fordi det ikke kunne dekrypteres.",unplayable:"Denne mediefil understøttes ikke af afspilleren.",title:"Noget gik galt.",unexpected:"Der opstod en uventet fejl."},common:{empty:"",ok:"OK"},menu:{settings:"Indstillinger",quality:"Kvalitet",audio:"Lyd",default:"Standard",speed:"Hastighed",captions:"Undertekster",playbackRate:"Afspilningshastighed",back:"Tilbage",off:"Fra",auto:"Automatisk",autoWithLabel:"Automatisk ({label})",subtitles:"Undertekster"}};const q=Object.freeze(Object.defineProperty({__proto__:null,default:w},Symbol.toStringTag,{value:"Module"}));var b={buttons:{play:"चलाउनुहोस्",pause:"रोक्नुहोस्",replay:"फेरि चलाउनुहोस्",mute:"म्यूट गर्नुहोस्",unmute:"अनम्यूट गर्नुहोस्"},seek:{forward:"{seconds} सेकेन्ड अगाडि सार्नुहोस्",backward:"{seconds} सेकेन्ड पछाडि सार्नुहोस्"},fullscreen:{enter:"पूर्ण स्क्रिन",exit:"पूर्ण स्क्रिनबाट बाहिर निस्कनुहोस्"},captions:{enable:"क्याप्शन अन गर्नुहोस्",disable:"क्याप्शन अफ गर्नुहोस्"},pip:{enter:"पिक्चर-इन-पिक्चर",exit:"पिक्चर-इन-पिक्चरबाट बाहिर निस्कनुहोस्"},live:{playing:"लाइभ चलिरहेको छ",seekToEdge:"लाइभमा जानुहोस्",badge:"लाइभ"},cast:{start:"कास्टिङ सुरु गर्नुहोस्",stop:"कास्टिङ रोक्नुहोस्",connecting:"जडान हुँदैछ"},airplay:{start:"AirPlay सुरु गर्नुहोस्",stop:"AirPlay रोक्नुहोस्"},slider:{seek:"समय सार्नुहोस्"},time:{current:"हालको समय",duration:"अवधि",remaining:"बाँकी समय",elapsedSuffix:"{duration} बितेको समय",durationSuffix:"{duration} अवधि",remainingSuffix:"{duration} बाँकी",showElapsed:"बितेको समय देखाउनुहोस्, {duration}।",showDuration:"अवधि देखाउनुहोस्, {duration}।",showRemaining:"बाँकी समय देखाउनुहोस्, {duration}।",toggleElapsed:"बितेको समय र बाँकी समयबीच टगल गर्नुहोस्।",toggleDuration:"अवधि र बाँकी समयबीच टगल गर्नुहोस्।",position:"{duration} मध्ये {current}",unknown:"मिडिया लोड भएको छैन, समय अज्ञात छ।"},playback:{rate:"प्लेब्याक दर {rate}"},volume:{mutedValue:"{percent}, म्यूट",muted:"म्यूट",label:"भोल्युम",value:"भोल्युम {value}"},status:{captionsOn:"क्याप्शन अन",captionsOff:"क्याप्शन अफ",paused:"रोकिएको",playing:"चलिरहेको",fullscreen:"पूर्ण स्क्रिन",pip:"पिक्चर इन पिक्चर",exitPip:"पिक्चर इन पिक्चरबाट बाहिर",seekedTo:"{time}मा सारियो"},container:{label:"मिडिया प्लेयर"},errors:{aborted:"मिडिया प्लेब्याक सकिनुअघि नै तपाईंले रोक्नुभयो।",network:"नेटवर्क वा सर्भरको समस्याका कारण यो मिडिया लोड गर्न सकिएन।",decode:"यो मिडिया चलाउन सकिएन। यो बिग्रिएको हुन सक्छ, वा तपाईंको ब्राउजरले यसको ढाँचालाई समर्थन नगर्न सक्छ।",source:"यो मिडिया लोड गर्न सकिएन। यो उपलब्ध नहुन सक्छ, वा तपाईंको ब्राउजरले यसको ढाँचालाई समर्थन नगर्न सक्छ।",encrypted:"यो मिडिया डिक्रिप्ट गर्न नसकिएकाले चलाउन सकिएन।",unplayable:"यो मिडिया प्लेयरले समर्थन गर्दैन।",title:"केही गलत भयो।",unexpected:"अप्रत्याशित त्रुटि भयो।"},common:{empty:"",ok:"बन्द गर्नुहोस्"},menu:{settings:"सेटिङहरू",quality:"गुणस्तर",audio:"अडियो",default:"पूर्वनिर्धारित",speed:"गति",captions:"क्याप्शन",playbackRate:"प्लेब्याक दर",back:"पछाडि",off:"बन्द",auto:"स्वतः",autoWithLabel:"स्वतः ({label})",subtitles:"उपशीर्षक"}};const H=Object.freeze(Object.defineProperty({__proto__:null,default:b},Symbol.toStringTag,{value:"Module"}));var m={buttons:{play:"播放",pause:"暫停",replay:"重播",mute:"靜音",unmute:"取消靜音"},seek:{forward:"快轉 {seconds} 秒",backward:"倒轉 {seconds} 秒"},fullscreen:{enter:"全螢幕",exit:"退出全螢幕"},captions:{enable:"開啟字幕",disable:"關閉字幕"},pip:{enter:"子母畫面",exit:"離開子母畫面"},live:{playing:"正在直播",seekToEdge:"跳轉至直播",badge:"直播"},cast:{start:"開始投放",stop:"停止投放",connecting:"連線中"},airplay:{start:"啟動 AirPlay",stop:"停止 AirPlay"},slider:{seek:"定位"},time:{current:"目前時間",duration:"總時長",remaining:"剩餘時間",elapsedSuffix:"已播放時間 {duration}",durationSuffix:"時長 {duration}",remainingSuffix:"剩餘 {duration}",showElapsed:"顯示已播放時間，{duration}。",showDuration:"顯示時長，{duration}。",showRemaining:"顯示剩餘時間，{duration}。",toggleElapsed:"在已播放時間和剩餘時間之間切換。",toggleDuration:"在時長和剩餘時間之間切換。",position:"{current}，總時長 {duration}",unknown:"媒體未載入，時間未知。"},playback:{rate:"播放速率 {rate}"},volume:{mutedValue:"{percent}，已靜音",muted:"已靜音",label:"音量",value:"音量 {value}"},status:{captionsOn:"字幕已開啟",captionsOff:"字幕已關閉",paused:"已暫停",playing:"正在播放",fullscreen:"全螢幕",pip:"子母畫面",exitPip:"離開子母畫面",seekedTo:"已跳轉至 {time}"},container:{label:"媒體播放器"},errors:{aborted:"您在媒體播放完成前停止了播放。",network:"由於網路或伺服器問題，無法載入此媒體。",decode:"無法播放此媒體。檔案可能已損毀，或您的瀏覽器可能不支援其格式。",source:"無法載入此媒體。媒體可能無法使用，或您的瀏覽器可能不支援其格式。",encrypted:"無法播放此媒體，因為無法解密。",unplayable:"播放器不支援此媒體。",title:"發生問題。",unexpected:"發生非預期的錯誤。"},common:{empty:"",ok:"關閉"},menu:{settings:"設定",quality:"畫質",audio:"音訊",default:"預設",speed:"速度",captions:"字幕",playbackRate:"播放速率",back:"返回",off:"關閉",auto:"自動",autoWithLabel:"自動（{label}）",subtitles:"字幕"}};const V=Object.freeze(Object.defineProperty({__proto__:null,default:m},Symbol.toStringTag,{value:"Module"}));export{A as D,C as a,M as b,s as c,d,I as e,P as f,S as g,T as h,$ as i,j,D as k,t as l,N as m,_ as n,r as o,L as p,O as q,x as r,e as s,c as t,l as u,q as v,H as w,V as z};
//# sourceMappingURL=zh-TW-Dgd8uLql.chunk.mjs.map
