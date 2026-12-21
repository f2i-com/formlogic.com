/*! bot.computer | Copyright 2026 f2i.com | Apache-2.0 | https://github.com/f2i-com/bot/blob/main/THIRD-PARTY-NOTICES.md */
(()=>{var di=Object.defineProperty;var ps=e=>{throw TypeError(e)};var mi=(e,t,a)=>t in e?di(e,t,{enumerable:!0,configurable:!0,writable:!0,value:a}):e[t]=a;var Pa=(e,t,a)=>mi(e,typeof t!="symbol"?t+"":t,a),sn=(e,t,a)=>t.has(e)||ps("Cannot "+a);var ot=(e,t,a)=>(sn(e,t,"read from private field"),a?a.call(e):t.get(e)),fa=(e,t,a)=>t.has(e)?ps("Cannot add the same private member more than once"):t instanceof WeakSet?t.add(e):t.set(e,a),Ha=(e,t,a,s)=>(sn(e,t,"write to private field"),s?s.call(e,a):t.set(e,a),a),_=(e,t,a)=>(sn(e,t,"access private method"),a);var ct=Math.PI*2,rn=[{id:"rest",label:"Rest",duration:0},{id:"wave",label:"Wave",duration:3.6},{id:"walk",label:"Walk",duration:1.16},{id:"dance",label:"Dance",duration:2.18},{id:"stretch",label:"Stretch",duration:5.6},{id:"squat",label:"Squat",duration:3.4}],to=Object.fromEntries(rn.map(({id:e,duration:t})=>[e,t]));function ao(e,t){let a=e%t/t;return a<0?a+1:a}var Ot=(e,t,a=2)=>Math.max(0,Math.cos(ct*(e-t)))**a;function fi(e){let t=ao(e,to.wave),a=1-.19*Ot(t,.79,5),s=a*Math.sin(ct*3*t),n=a*Math.cos(ct*3*t);return{rightArmLift:10+64*a+4*s,rightShoulder:26+6*n,rightArmRoll:28+35*a-7*s,rightElbow:114+10*s,rightWristBend:21*n,rightWristTurn:35*a+9*s,leftArmLift:5+3*a,leftShoulder:-4+2*Math.cos(ct*t),leftElbow:8+4*a,torsoTurn:-4*a+1.7*s,torsoLean:-3.4*a,headTurn:8*a-2.5*s,headTilt:4*a,headNod:3.5*Ot(t,.8),rootY:.014*Math.sin(ct*t)}}function gi(e){let t=ao(e,to.walk),a=Math.cos(ct*t),s=Math.sin(ct*t),n=l=>4+12*Ot(l,.105,4)+52*Ot(l,.66,2.5),r=l=>3+24*Math.cos(ct*l),i=l=>{let u=-10*Ot(l,.01,3)+27*Ot(l,.5,3)-7*Ot(l,.83,5);return Math.min(43,Math.max(-31,n(l)-r(l)-u))};return{leftHip:r(t),rightHip:r(t+.5),leftKnee:n(t),rightKnee:n(t+.5),leftAnkleFlex:i(t),rightAnkleFlex:i(t+.5),leftShoulder:-18*a-3*s,rightShoulder:18*a+3*s,leftArmLift:4,rightArmLift:4,leftElbow:15-7*a,rightElbow:15+7*a,torsoTurn:5.8*a,torsoPitch:3.2+1.3*Math.cos(2*ct*t),headTurn:-3.1*a,headNod:-2-1.6*Math.cos(2*ct*t),torsoLean:-1.9*s,rootSway:.048*s,groundFeet:1}}function Ei(e){let t=ao(e,to.dance),a=Math.sin(ct*t),s=Math.cos(ct*t),n=.5+.5*Math.cos(2*ct*t-.32),r=Math.sin(ct*t-.19),i=Math.sin(ct*t-.68);return{leftArmLift:43+32*r,rightArmLift:43-32*r,leftShoulder:14-18*s,rightShoulder:14+18*s,leftArmRoll:31+26*r,rightArmRoll:31-26*r,leftElbow:51+31*i,rightElbow:51-31*i,leftHip:9+12*a+5*n,rightHip:9-12*a+5*n,leftHipOut:4+16*Ot(t,.25),rightHipOut:4+16*Ot(t,.75),leftKnee:8+14*n+22*Ot(t,.24),rightKnee:8+14*n+22*Ot(t,.74),torsoTurn:13*s,torsoLean:6.7*a,torsoPitch:2+4*n,headTurn:-9*s+3*Math.sin(2*ct*t),headTilt:-4*a,headNod:-2+6*n,leftHipTwist:9*Ot(t,.25,3),rightHipTwist:9*Ot(t,.75,3),leftAnkleFlex:4+9*n-10*Ot(t,.25,3),rightAnkleFlex:4+9*n-10*Ot(t,.75,3),rootSway:-.17*a,groundFeet:1}}function Oi(e){let t=ao(e,to.stretch),a=Math.sin(ct*t+.92),s=.5+.5*a,n=1-s;return{leftArmLift:24+132*s,rightArmLift:24+132*n,leftElbow:50-43*s,rightElbow:50-43*n,leftArmRoll:28+34*s,rightArmRoll:28+34*n,leftShoulder:9-12*s,rightShoulder:9-12*n,leftWristBend:9-16*s,rightWristBend:9-16*n,torsoLean:14*a,torsoPitch:-4,headNod:-9-4*a*a,headTilt:-7*a,headTurn:12*a}}function yi(e){let t=ao(e,to.squat),a=.5+.5*Math.cos(ct*t),s=a*a*(3-2*a),n=5+69*s,r=8+91*s;return{leftHip:n,rightHip:n,leftKnee:r,rightKnee:r,leftAnkleFlex:r-n,rightAnkleFlex:r-n,plantFeet:1,torsoPitch:3+23*s,headNod:-2-19*s,leftShoulder:4+62*s,rightShoulder:4+62*s,leftArmLift:4+6*s,rightArmLift:4+6*s,leftElbow:9+12*s,rightElbow:9+12*s}}function ln(e,t=0){let a=Number.isFinite(t)?t:0;switch(e){case"wave":return fi(a);case"walk":return gi(a);case"dance":return Ei(a);case"stretch":return Oi(a);case"squat":return yi(a);default:return{}}}var cn=rn.filter(({duration:e})=>e>0),Ai={walk:4,dance:2},ds=new Map(cn.map(({id:e,duration:t})=>[e,Math.round(t*(Ai[e]||1)*1e3)])),hn=globalThis.matchMedia?.("(prefers-reduced-motion: reduce)"),Ti=Math.PI*2;function un(e){return ds.get(e)||0}function bo(e){let t=Math.max(0,Math.min(e,1));return t*t*(3-2*t)}function ms(e,t,a,s){if(!ds.has(t))return;let n=fs(e,a);e.bodyMotion={id:t,start:a,end:a+s,from:n}}function fs(e,t,a=hn?.matches){let s=e?.bodyMotion;if(!s||t<s.start||t>=s.end)return null;let n=t-s.start,r=s.end-t,i=ln(s.id,a?.2:n/1e3);if(a)return i;let l=s.id==="wave",u=bo(l?(n-50)/260:n/180),h=bo(r/(l?310:240));for(let c of Object.keys(i))i[c]*=l&&c==="rightElbow"?bo(r/140):h;if(s.id==="walk"){let c=n/(s.end-s.start),o=Ti*c;i.rootX=.56*(1-Math.cos(o)),i.rootZ=.56*Math.sin(o),i.rootYaw=360*c}if(u<1){let c=s.from||{};for(let o of new Set([...Object.keys(c),...Object.keys(i)])){let d=c[o]||0,p=(i[o]||0)-d;o==="rootYaw"&&(p-=360*Math.round(p/360)),i[o]=d+p*(l&&o==="rightElbow"?bo(n/140):u)}}return i}function pn(e,t,a=hn?.matches){let s=e.guideTravel;if(s){let r=ln("walk",a?.2:s.elapsed*1.28);for(let i of Object.keys(r))r[i]*=s.stride;return r.rootYaw=s.facing*(68-44*s.point),r}let n=fs(e,t,a);return!e.tourPointing||!e.guideDirection?n:{...n,rootX:0,rootZ:0,rootYaw:24*e.guideDirection.x}}function dn(e,t){let a=e.guideDirection;if(!a)return null;let s=e.tourPointing||e.guideTravel;if(!s&&(t||["thumbsup","think","shrug"].includes(e.emote)))return null;let n=Math.atan2(-a.y,Math.abs(a.x));return{side:a.x<0?-1:1,elevation:Math.max(s?-1.5:-.95,Math.min(s?1.5:1.12,n)),weight:e.guideTravel?.point??1}}function mn(e){let t=e?.x||0;return Math.sign(t)*Math.min(1,Math.max(0,(Math.abs(t)-.25)/.6))}function gs(e,t,{reducedMotion:a=hn?.matches,framing:s}={}){let n=pn(e,t,a),r=n||{};if(r.rootX!==void 0){let p=s==="bust"||s==="portrait"?.22:s==="half"?.65:1;r.rootX*=p,r.rootZ*=p}let i=e.x||{},l=t/1e3,u=!a&&e.idleLife!==!1?Math.sin(l*1.9):0,h=a?1:Math.sin(l*11),c=a?1:Math.sin(l*13),o=a?0:Math.abs(Math.sin(l*15));r.headTurn=(r.headTurn||0)+e.lookX*10+i.shake*c*18,r.headTilt=(r.headTilt||0)+i.tilt*11,r.headNod=(r.headNod||0)+e.lookY*6+i.nod*h*9+i.bow*7+e.energy*2,r.torsoPitch=(r.torsoPitch||0)+i.bow*22,r.rootY=(r.rootY||0)+u*.012+i.bounce*o*.055;for(let p of["left","right"])r[p+"ArmLift"]=(r[p+"ArmLift"]||0)+i.shrug*30,r[p+"Elbow"]=(r[p+"Elbow"]||0)+i.shrug*60;r.thumbUp=i.thumbUp,r.rightShoulder=(r.rightShoulder||0)+i.thumbUp*32+i.think*40,r.rightElbow+=i.thumbUp*92+i.think*120,r.rightArmRoll=(r.rightArmRoll||0)-i.think*30,r.rightWristTurn=(r.rightWristTurn||0)+i.thumbUp*18;let d=dn(e,n);if(d){let p=d.side>0?"left":"right",m=!!(e.tourPointing||e.guideTravel);if(m&&p==="right"&&(e.bodyMotion?.id==="wave"||i.thumbUp||i.think)){for(let E of["ArmLift","Shoulder","Elbow","ArmRoll","WristTurn","WristBend"])r["left"+E]=r["right"+E]||0;r.leftThumbUp=r.thumbUp,r.thumbUp=0}let f=d.elevation*180/Math.PI,g={ArmLift:(m?80:78)+f,Elbow:m?10:26,Shoulder:m?8:15,WristTurn:m?32:50,WristBend:m?-24:0,ArmRoll:0};for(let[E,T]of Object.entries(g)){let R=r[p+E]||0;r[p+E]=R+(T-R)*d.weight}m&&(r[p+"Point"]=d.weight)}return{pose:r,waving:!!(n&&e.bodyMotion?.id==="wave"&&!e.guideDirection&&!e.guideTravel),movementSpace:!!(n&&!e.guideTravel&&!e.tourPointing),presenting:!!e.guideDirection,pointingPan:mn(e.guideDirection)}}var ys=[{id:"side_sweep",label:"Studio Side-Sweep"},{id:"long_waves",label:"Long Flowing Waves"},{id:"sleek_bob",label:"Sleek Concierge Bob"},{id:"quiff",label:"Textured Quiff"},{id:"curly_halo",label:"Curly Crown"},{id:"pixie",label:"Modern Pixie Crop"},{id:"updo_bun",label:"Poised High Bun"},{id:"shoulder_lob",label:"Shoulder Lob"},{id:"long_straight",label:"Long & Straight"},{id:"ponytail",label:"Ponytail"},{id:"afro",label:"Afro"},{id:"braids",label:"Twin Braids"},{id:"pigtails",label:"Pigtails"},{id:"space_buns",label:"Space Buns"},{id:"mohawk",label:"Mohawk"},{id:"buzz",label:"Clean Buzz Fade"},{id:"none",label:"Smooth / Bald"}],fn=[{id:"blazer",label:"Concierge Blazer"},{id:"suit_tie",label:"Executive Suit & Tie"},{id:"sweater",label:"Studio Crewneck"},{id:"turtleneck",label:"Architect Turtleneck"},{id:"hoodie",label:"Startup Hoodie"},{id:"vest",label:"Support Vest & Shirt"},{id:"polo",label:"Polo Shirt"},{id:"scoop",label:"Scoop-Neck Top"},{id:"apron",label:"Barista Apron"},{id:"tee",label:"Graphic Tee"},{id:"shirt",label:"Button-Up Shirt"},{id:"cardigan",label:"Cozy Cardigan"},{id:"jacket",label:"Zip Jacket"},{id:"rugby_shirt",label:"Striped Rugby Shirt"},{id:"field_overshirt",label:"Field Overshirt"},{id:"track_jacket",label:"Track Jacket"},{id:"cyber",label:"Android Chassis"}],As=[{id:"none",label:"None"},{id:"classic",label:"Studio Frames"},{id:"round",label:"Round Wire"},{id:"bold",label:"Bold Horn-Rim"},{id:"cat_eye",label:"Cat-Eye"},{id:"aviator",label:"Aviators"},{id:"shades",label:"Tinted Shades"},{id:"visor",label:"Holo Visor"}];var Ts=[{id:"none",label:"None"},{id:"beanie",label:"Beanie"},{id:"cap",label:"Cap"},{id:"headband",label:"Headband"},{id:"beret",label:"Beret"},{id:"headphones",label:"Headphones"},{id:"headscarf",label:"Headscarf"},{id:"bow",label:"Hair Bow"},{id:"flower",label:"Flower"},{id:"tiara",label:"Tiara"},{id:"fedora",label:"Fedora"},{id:"chef",label:"Chef's Hat"}];var Is=[{id:"wave",label:"Wave"},{id:"smile",label:"Smile"},{id:"wink",label:"Wink"},{id:"nod",label:"Nod"},{id:"shake",label:"Shake head"},{id:"laugh",label:"Laugh"},{id:"think",label:"Think"},{id:"surprised",label:"Surprised"},{id:"shrug",label:"Shrug"},{id:"thumbsup",label:"Thumbs up"},{id:"tilt",label:"Tilt head"},{id:"bow",label:"Bow"},...cn.filter(({id:e})=>e!=="wave").map(({id:e,label:t})=>({id:e,label:t})),{id:"rest",label:"Rest"}],jt={framing:"half",stageShape:"card",bgStyle:"studio_dark",bgColor:"#141b2d",bgAccent:"#2b6cb0",haloGlow:!0,bodyScale:1,headScale:1,neckLength:1,neckWidth:.95,shoulderWidth:.96,shoulderSlope:.08,chestWidth:.94,waistWidth:.8,hipWidth:.94,torsoLength:1,armThickness:.94,posture:"welcoming",genderStyle:"feminine",headWidth:.97,headHeight:1,cheekboneWidth:1.02,jawWidth:.9,chinLength:0,chinRoundness:.65,earSize:1,earStyle:"human",skinColor:"#f1c6b0",blushIntensity:.24,synthFinish:0,eyeSize:1.04,eyeSpacing:1,eyeTilt:.06,irisColor:"#3b82a6",lashStyle:"lush",browThickness:.92,browArch:.22,noseLength:1,noseWidth:.96,mouthWidth:.98,lipFullness:1.08,lipColor:"#d6687c",hairStyle:"long_waves",hairColor:"#3c2734",hairHighlight:"#7b546c",facialHair:"none",outfitStyle:"blazer",outfitPrimary:"#1e2f4d",outfitSecondary:"#f4f6fb",outfitAccent:"#38bdf8",glasses:"none",glassesColor:"#1f2430",headsetMic:!0,nameBadge:!0,restSmile:0,browMood:0,eyeOpen:0,freckles:0,eyeshadow:0,eyeshadowColor:"#7a5c8f",browColor:"",earrings:"none",earringColor:"#e6c35c",headwear:"none",headwearColor:"#b4452f",neckwear:"none",neckwearColor:"#d9a441",fringe:!1,ageLines:0,beautyMark:!1,dimples:0,eyeliner:0,noseStud:!1,irisColor2:"",brooch:"none",broochColor:"#e6c35c"},Ss=[{id:"aria",persona:"friendly",name:"Aria",role:"Website Concierge",tagline:"Classic SitePal hostess with headset & warm soprano voice",voicePreset:"arctic_slt",voiceOverrides:{gender:"female",neuralCharacter:2,pitchHz:192,speed:1.05,expressiveness:1.08,warmth:.66},greeting:"[cheerful] Hi! [wave] Welcome to our website! I'm Aria, your virtual companion. Click below to ask me any question! [wink]",avatar:{...jt,earrings:"studs",restSmile:.25}},{id:"marcus",persona:"professional",name:"Marcus",role:"Executive Advisor",tagline:"Broad-shouldered tailored suit & confident baritone",voicePreset:"arctic_bdl",voiceOverrides:{gender:"male",neuralCharacter:1,pitchHz:112,speed:1.04,expressiveness:1,warmth:.62},greeting:"Hello and welcome! [nod] I'm Marcus. I can walk you through our plans, features, or technical documentation anytime.",avatar:{...jt,browMood:-.2,restSmile:.15,genderStyle:"masculine",bgStyle:"sky_glass",neckWidth:1.08,shoulderWidth:1.16,shoulderSlope:.02,chestWidth:1.12,waistWidth:.96,hipWidth:.96,armThickness:1.08,posture:"presenter",headWidth:1.03,jawWidth:1.08,chinLength:.08,chinRoundness:.82,skinColor:"#cf936e",blushIntensity:.1,eyeSize:.96,eyeTilt:0,irisColor:"#4f6d4a",lashStyle:"subtle",browThickness:1.24,browArch:.08,noseWidth:1.06,mouthWidth:1.04,lipFullness:.9,lipColor:"#ad686d",hairStyle:"quiff",hairColor:"#232631",hairHighlight:"#4c546b",facialHair:"stubble",outfitStyle:"suit_tie",outfitPrimary:"#1b263b",outfitSecondary:"#f8fafc",outfitAccent:"#2563eb",glasses:"none",headsetMic:!1}},{id:"chloe",persona:"bubbly",name:"Chloe",role:"Product Support",tagline:"Friendly studio sweater, round frames & lively voice",voicePreset:"bright",voiceOverrides:{gender:"female",neuralCharacter:4,pitchHz:214,speed:1.08,expressiveness:1.18,warmth:.72},greeting:"[happy] Hey there! [wave] Need a quick hand finding something? Just type a question and I'll answer right away! [smile]",avatar:{...jt,freckles:.55,restSmile:.35,browMood:.3,bgStyle:"warm_cream",shoulderWidth:.92,waistWidth:.78,posture:"welcoming",headWidth:.99,jawWidth:.92,chinRoundness:.72,skinColor:"#f6d8c8",blushIntensity:.3,eyeSize:1.1,irisColor:"#7c5836",lashStyle:"lush",hairStyle:"sleek_bob",hairColor:"#7c3f2c",hairHighlight:"#b86b4d",lipColor:"#db6b7b",outfitStyle:"sweater",outfitPrimary:"#0f766e",outfitSecondary:"#ffffff",outfitAccent:"#5eead4",glasses:"round",glassesColor:"#43342b",headsetMic:!0}},{id:"viktor",persona:"calm",name:"Viktor",role:"Solutions Architect",tagline:"Minimalist turtleneck, sculpted beard & resonant voice",voicePreset:"arctic_rms",voiceOverrides:{gender:"male",neuralCharacter:5,pitchHz:94,speed:1,expressiveness:.96,chestResonance:.75},greeting:"[calm] Greetings. I'm Viktor. Ask me how our self-contained WebAssembly architecture runs with zero cloud servers.",avatar:{...jt,browMood:-.45,genderStyle:"masculine",bgStyle:"emerald_mist",shoulderWidth:1.12,chestWidth:1.08,waistWidth:.92,posture:"confident",headWidth:1,cheekboneWidth:1.08,jawWidth:1.04,chinLength:.12,skinColor:"#eab69b",blushIntensity:.08,eyeSize:.95,irisColor:"#3b6998",lashStyle:"subtle",browThickness:1.28,lipFullness:.88,lipColor:"#b46c72",hairStyle:"side_sweep",hairColor:"#3b302a",hairHighlight:"#69584f",facialHair:"beard",outfitStyle:"turtleneck",outfitPrimary:"#1e222b",outfitSecondary:"#334155",outfitAccent:"#10b981",glasses:"classic",glassesColor:"#18181b",headsetMic:!1}},{id:"nova",persona:"witty",name:"Nova-7",role:"Cybernetic Companion",tagline:"Synth-porcelain android chassis, holo visor & crisp vocal tract",voicePreset:"female",voiceOverrides:{gender:"female",neuralCharacter:3,pitchHz:202,tractLengthCm:14.1,crispness:1.28,expressiveness:.92},greeting:"Systems online! [tilt] I am Nova Seven, running 100 percent locally inside your browser via WebAssembly.",avatar:{...jt,bgStyle:"studio_dark",shoulderWidth:1.02,shoulderSlope:-.1,chestWidth:.98,waistWidth:.74,posture:"presenter",skinColor:"#dce5f2",blushIntensity:.12,synthFinish:.85,earStyle:"cyber",eyeSize:1.08,eyeTilt:.12,irisColor:"#06b6d4",lashStyle:"classic",lipColor:"#7e8ce0",hairStyle:"pixie",hairColor:"#1e293b",hairHighlight:"#38bdf8",outfitStyle:"cyber",outfitPrimary:"#0f172a",outfitSecondary:"#1e293b",outfitAccent:"#22d3ee",glasses:"visor",glassesColor:"#06b6d4",headsetMic:!1}},{id:"arthur",persona:"curious",name:"Prof. Arthur",role:"Knowledge Curator",tagline:"Distinguished scholar with classic mustache & warm timbre",voicePreset:"deep",voiceOverrides:{gender:"male",neuralCharacter:6,pitchHz:90,speed:.95,warmth:.82,expressiveness:1.05},greeting:"[warmth=0.85] Good day! [bow] I am Professor Arthur. Feel free to inquire about any topic in my AIML knowledge base.",avatar:{...jt,restSmile:.2,browMood:.25,genderStyle:"masculine",bgStyle:"sunset",shoulderWidth:1.08,chestWidth:1.1,waistWidth:1.06,posture:"relaxed",headWidth:1.04,jawWidth:1.05,chinLength:.06,skinColor:"#dfa482",blushIntensity:.14,eyeSize:.94,irisColor:"#5c6f84",lashStyle:"subtle",browThickness:1.38,lipFullness:.85,lipColor:"#a8686c",hairStyle:"buzz",hairColor:"#94a3b8",hairHighlight:"#e2e8f0",facialHair:"mustache",outfitStyle:"vest",outfitPrimary:"#5b3e31",outfitSecondary:"#f8f4ec",outfitAccent:"#d97706",glasses:"round",glassesColor:"#78552b",headsetMic:!1}}];function ce(e,t,a){return Math.max(t,Math.min(a,e))}function Ze(e,t=[230,180,155]){let a=String(e||"").trim().replace(/^#/,"");if(a.length===3){let s=parseInt(a[0]+a[0],16),n=parseInt(a[1]+a[1],16),r=parseInt(a[2]+a[2],16);return Number.isFinite(s+n+r)?[s,n,r]:t}if(a.length>=6){let s=parseInt(a.slice(0,2),16),n=parseInt(a.slice(2,4),16),r=parseInt(a.slice(4,6),16);return Number.isFinite(s+n+r)?[s,n,r]:t}return t}function L([e,t,a],s=1){let n=ce(Math.round(e),0,255),r=ce(Math.round(t),0,255),i=ce(Math.round(a),0,255);return s>=.999?`rgb(${n}, ${r}, ${i})`:`rgba(${n}, ${r}, ${i}, ${s.toFixed(3)})`}function le([e,t,a],s,n=0){return[e*s+n*14,t*s-Math.abs(n)*4,a*s-n*10]}function _e(e,t,a){return[e[0]+(t[0]-e[0])*a,e[1]+(t[1]-e[1])*a,e[2]+(t[2]-e[2])*a]}function bs(){return{jaw:.045,tH:.46,tF:.5,tTip:.16,lipR:.04,lipS:.08,lipC:.2,velum:0,energy:0,voicing:0,noise:0,f0:160,f1:500,f2:1500,f3:2500,pitchSt:0,phone:"",ipa:"",word:"",glotPhase:0,wavePhase:0,lastTickMs:0,blinkStartMs:-1e3,nextBlinkMs:1600,saccadeX:0,saccadeY:0,nextSaccadeMs:1100,lookX:0,lookY:0,emote:"",emoteUntilMs:0,bodyMotion:null,mood:"",idleLife:!0,nextIdleMs:0,x:Object.fromEntries(Hs.map(e=>[e,0]))}}var Hs=["smile","frown","browUp","browIn","eyeWide","mouthO","wink","nod","shake","tilt","bow","bounce","shrug","think","laugh","gazeX","gazeY","shut","thumbUp"],Ii=new Set(["browIn","eyeWide","tilt","gazeX","gazeY"]),Ho={smile:{smile:.85,browUp:.3,eyeWide:-.12},wave:{smile:.75,browUp:.3},walk:{smile:.3},dance:{smile:.8,browUp:.25},stretch:{eyeWide:-.12},squat:{browIn:-.15},wink:{smile:.7,wink:1,tilt:.3},nod:{nod:1,smile:.3},shake:{shake:1,browIn:.25},laugh:{smile:1,eyeWide:-.6,browUp:.35,bounce:1,laugh:1},think:{think:1,browIn:-.3,tilt:-.7,gazeX:-.55,gazeY:-.55},surprised:{browUp:1,eyeWide:.9,mouthO:.75},shrug:{shrug:1,browUp:.7,tilt:.45,frown:.2},tilt:{tilt:1,smile:.3},bow:{bow:1,smile:.3},thumbsup:{smile:.8,browUp:.35,thumbUp:1},lookleft:{gazeX:-.95},lookright:{gazeX:.95},lookup:{gazeY:-.85,browUp:.3},lookdown:{gazeY:.85},chuckle:{smile:.8,eyeWide:-.35,browUp:.2,bounce:.45,laugh:.5},giggle:{smile:.9,eyeWide:-.5,tilt:.35,bounce:.7,laugh:.6},guffaw:{smile:1,shut:.7,browUp:.5,bounce:1,laugh:1},nervous:{smile:.4,browIn:.7,gazeX:.5,bounce:.3,laugh:.4},evil:{smile:.75,browIn:-.95,eyeWide:-.3,bounce:.45,laugh:.7,tilt:-.3},sigh:{browIn:.5,eyeWide:-.35,bow:.3,frown:.2},yawn:{shut:.85,browUp:.55,tilt:.3,mouthO:.9},sniff:{browIn:.6,frown:.3,eyeWide:-.2},pant:{bounce:.6,mouthO:.35,browIn:.3},phew:{browUp:.6,smile:.4,eyeWide:-.25},worried:{browIn:.85,eyeWide:.6,mouthO:.35},puzzled:{browUp:.7,tilt:.55,browIn:.3},aha:{browUp:.8,smile:.7,eyeWide:.3},ooh:{browUp:.7,mouthO:.6,eyeWide:.4},aww:{smile:.7,browIn:.6,tilt:.5,eyeWide:-.2},relief:{smile:.5,eyeWide:-.45,browUp:.2},disgust:{browIn:-.6,frown:.75,eyeWide:-.45,tilt:-.3},hum:{smile:.4,eyeWide:-.35,tilt:.35},groan:{frown:.6,browIn:.5,eyeWide:-.55,tilt:-.3},scream:{browUp:1,eyeWide:1,mouthO:1},cry:{browIn:.95,frown:.9,shut:.55,bow:.25},shush:{browUp:.35,eyeWide:.25,mouthO:.5},psst:{gazeX:-.6,tilt:-.35,browUp:.35},tsk:{shake:.55,browIn:-.45},kiss:{mouthO:.85,shut:.6,smile:.2},shiver:{bounce:.85,browIn:.5,shrug:.7},angry:{browIn:-1,frown:.5,eyeWide:-.3},raspberry:{shut:.5,mouthO:.4,tilt:.3},whistle:{mouthO:.7,browUp:.45},cough:{bow:.35,shut:.6,bounce:.3},hiccup:{bounce:.9,browUp:.6,eyeWide:.45},sneeze:{shut:1,bow:.55,browIn:.4},sleep:{shut:1,tilt:.5,bow:.2},idle_tilt_left:{tilt:-.42},idle_tilt_right:{tilt:.42,smile:.2},idle_smile:{smile:.5,browUp:.15},idle_brows:{browUp:.55},idle_glance_left:{gazeX:-.6,gazeY:-.1},idle_glance_right:{gazeX:.6,gazeY:-.1},happy:{smile:.7,browUp:.22},excited:{smile:.9,browUp:.65,eyeWide:.3},calm:{smile:.22,eyeWide:-.1},sad:{browIn:.9,frown:.85,eyeWide:-.2,bow:.15,gazeY:.3},serious:{browIn:-.75,eyeWide:-.12}},Si={happy:"smile",grin:"smile",yes:"nod",no:"shake",cackle:"laugh",hoho:"laugh",snicker:"chuckle",hehe:"giggle",gasp:"surprised",hmm:"think",um:"think",uh:"think",mm:"relief",ahh:"relief",mhm:"nod","uh-huh":"nod","uh-uh":"shake","uh-oh":"worried",huh:"puzzled",oh:"ooh",ugh:"disgust",eww:"disgust",sob:"cry",whimper:"cry",shh:"shush",brr:"shiver",grr:"angry",fweet:"whistle",ahem:"cough",snore:"sleep"},ws={smile:1900,wink:750,nod:1e3,shake:1150,laugh:1700,think:2e3,surprised:1500,shrug:1500,tilt:1500,bow:1300,thumbsup:1900,lookleft:1300,lookright:1300,lookup:1300,lookdown:1300,sad:2400,serious:2e3,excited:1800,calm:1800},Es=[["idle_tilt_left",1500],["idle_tilt_right",1500],["idle_smile",1700],["idle_brows",800],["idle_glance_left",1100],["idle_glance_right",1100]];function wa(e,t,a,s=performance.now()){if(!e||!t)return;let n=String(t).toLowerCase(),r=Si[n]||n;if(r==="rest"){e.bodyMotion=null,e.emote="",e.emoteUntilMs=s,e.nextIdleMs=0;return}if(r==="blink"){e.blinkStartMs=s;return}if(!Object.prototype.hasOwnProperty.call(Ho,r))return;e.emote=r;let i=a>0?a:un(r)||ws[r]||1800;e.emoteUntilMs=s+i,ms(e,r,s,i)}function Na(e,t){if(!e)return;let a=String(t||"").toLowerCase();e.mood=Object.prototype.hasOwnProperty.call(Ho,a)?a:""}function Ns(e,t,a=0){let s=e?.words||[],n=s.length,r=e?.duration||0,i=0,l=(t||[]).map(u=>{if(u.sound){let o=`[${u.name}]`;for(let d=i;d<n;d++){let p=s[d];if(p.word===o)return i=d+1,{...u,t:Math.max(0,p.start-.04),ms:Math.max(350,(p.end-p.start)*1e3+120)}}}let h=u.word||0;a>0&&n>0&&a!==n&&(h=Math.round(h/a*n));let c=0;return n>0&&h>0&&(c=h>=n?Math.max(0,r-.3):Math.max(0,s[h].start-.08)),{...u,t:c}});return l.sort((u,h)=>u.t-h.t),{items:l,next:0}}function Ms(e,t=.34){let a=(e||[]).slice().sort((l,u)=>(l.word||0)-(u.word||0)),s=new Map,n=-1,r=0;return{items:a.map(l=>{let u=l.word||0;(u!==n||l.name==="rest")&&s.clear(),n=u;let h=u*t+(l.pauseMs||0)/1e3+r;if(l.type==="action"&&l.name!=="rest"){let c=un(l.name),o=c?"body":l.name==="blink"?"eyes":"expression",d=s.get(o)||0;d>h&&(r+=d-h,h=d);let p=l.ms||c||ws[l.name]||(l.name==="blink"?145:1800);s.set(o,h+p/1e3)}return{...l,t:h}}),next:0}}function wo(e,t,a,s=performance.now()){if(t)for(;t.next<t.items.length&&t.items[t.next].t<=a;){let n=t.items[t.next++];n.type==="mood"?Na(e,n.name):wa(e,n.name,n.ms,s)}}function Rs(e,t,a=150){if(!e||!e.visemes||!e.visemes.length)return null;let s=e.visemeFields&&e.visemeFields.length||9,n=e.visemeRate||200,r=Math.floor(e.visemes.length/s);if(r<=0)return null;let i=ce(t*n,0,r-1),l=Math.floor(i),u=Math.min(r-1,l+1),h=i-l,c=e.visemes,o=l*s,d=u*s,p=(f,g)=>f+(g-f)*h,m={jaw:p(c[o],c[d]),tH:p(c[o+1],c[d+1]),tF:p(c[o+2],c[d+2]),tTip:p(c[o+3],c[d+3]),lipR:p(c[o+4],c[d+4]),lipS:p(c[o+5],c[d+5]),lipC:p(c[o+6],c[d+6]),velum:p(c[o+7],c[d+7]),energy:p(c[o+8],c[d+8]),f0:a,f1:500,f2:1500,f3:2500,voicing:0,noise:0,phone:"",ipa:"",word:""};if(e.acoustics&&e.acoustics.length>=6){let f=e.acousticFields&&e.acousticFields.length||6,g=e.acoustics,E=l*f,T=u*f;T+5<g.length&&(m.f0=p(g[E],g[T]),m.f1=p(g[E+1],g[T+1]),m.f2=p(g[E+2],g[T+2]),m.f3=p(g[E+3],g[T+3]),m.voicing=p(g[E+4],g[T+4]),m.noise=p(g[E+5],g[T+5]))}else m.voicing=m.energy;if(e.phones)for(let f=0;f<e.phones.length;f++){let g=e.phones[f];if(t>=g.start&&t<g.end){m.phone=g.phone,m.ipa=g.ipa;break}}if(e.words)for(let f=0;f<e.words.length;f++){let g=e.words[f];if(t>=g.start&&t<g.end){m.word=g.word;break}}if(e.segments&&e.segments.length){let f=e.segments[0];for(let g=0;g<e.segments.length;g++){let E=e.segments[g];if(t>=E.start&&t<=E.end){f=E;break}t>=E.start&&(f=E)}m.segPitch=f.pitchHz}return m}function Ws(e,t,a,s=null,n=160){let r=e.lastTickMs>0?Math.min(.05,(t-e.lastTickMs)/1e3):.016;if(e.lastTickMs=t,e.emote&&t>e.emoteUntilMs&&(e.emote=""),e.idleLife!==!1){if(a||e.emote&&!e.emote.startsWith("idle_")||!e.nextIdleMs)e.nextIdleMs=t+5e3+Math.random()*7e3;else if(!e.emote&&t>=e.nextIdleMs){let[U,$]=Es[Math.floor(Math.random()*Es.length)];e.emote=U,e.emoteUntilMs=t+$,e.nextIdleMs=t+$+6e3+Math.random()*9e3}}else e.nextIdleMs=0,e.emote.startsWith("idle_")&&(e.emote="");let i=e.emote?Ho[e.emote]:null,l=e.mood?Ho[e.mood]:null,u=e.x,h=1-Math.exp(-r*13);for(let U of Hs){let $=0;i&&i[U]!==void 0?$=i[U]:l&&l[U]!==void 0&&($=l[U]*.7),u[U]+=($-u[U])*h,!Ii.has(U)&&u[U]<5e-4&&(u[U]=0)}let c=.5+.5*Math.sin(t*.0019),o=.09+u.smile*.3,d=u.laugh*(.2+.14*Math.abs(Math.sin(t*.019))),p=a||{jaw:.038+.012*c+u.mouthO*.3+d,tH:.46,tF:.5,tTip:.16,lipR:.03+u.mouthO*.5,lipS:o,lipC:.22*(1-Math.max(u.mouthO,u.laugh)),velum:0,energy:0,voicing:0,noise:0,f0:n,f1:500,f2:1500,f3:2500,phone:"",ipa:"",word:""},m=1-Math.exp(-r*(a?38:10)),f=1-Math.exp(-r*(a?22:7.5));e.jaw+=(p.jaw-e.jaw)*m,e.tH+=(p.tH-e.tH)*m,e.tF+=(p.tF-e.tF)*m,e.tTip+=(p.tTip-e.tTip)*m,e.lipR+=(p.lipR-e.lipR)*m,e.lipS+=(Math.max(p.lipS,u.smile*.3)-e.lipS)*m,e.lipC+=(p.lipC-e.lipC)*m,e.velum+=(p.velum-e.velum)*f,e.energy+=(p.energy-e.energy)*m,e.voicing+=(p.voicing-e.voicing)*m,e.noise+=(p.noise-e.noise)*m,e.f0+=(p.f0-e.f0)*f,e.f1+=(p.f1-e.f1)*f,e.f2+=(p.f2-e.f2)*f,e.f3+=(p.f3-e.f3)*f,e.phone=p.phone||"",e.ipa=p.ipa||"",e.word=p.word||"";let g=a?.segPitch||n||150,E=e.voicing>.12?12*Math.log2(Math.max(50,e.f0)/Math.max(50,g)):0;e.pitchSt+=(ce(E,-6,9)-e.pitchSt)*f,e.glotPhase=(e.glotPhase+r*(6+e.f0*.055))%1,e.wavePhase=(e.wavePhase+r*(1.7+e.energy*1.4))%1,t>=e.nextBlinkMs&&(e.blinkStartMs=t,e.nextBlinkMs=t+2500+Math.random()*3100),t>=e.nextSaccadeMs&&(e.saccadeX=(Math.random()-.5)*.24,e.saccadeY=(Math.random()-.5)*.16,e.nextSaccadeMs=t+1200+Math.random()*2200);let T=e.saccadeX,R=e.saccadeY;s&&s.active&&(T=ce(s.nx,-1,1)*.92+e.saccadeX*.22,R=ce(s.ny,-1,1)*.85+e.saccadeY*.22);let W=Math.min(1,Math.abs(u.gazeX)+Math.abs(u.gazeY));W>.02&&(T+=(u.gazeX-T)*W,R+=(u.gazeY-R)*W);let C=1-Math.exp(-r*8.5);e.lookX+=(T-e.lookX)*C,e.lookY+=(R-e.lookY)*C}function ks(e,t,a){let s=a.framing||"half",n=240,r=240,i=18;if(s==="bust")n=205,r=210,i=6;else if(s==="half"){n=265,r=290;let o=(a.headHeight??1)*(a.headScale??1),d=["quiff","updo_bun","space_buns","mohawk","afro","curly_halo"].includes(a.hairStyle);i=a.headwear&&a.headwear!=="none"||d?46:46+ce(17-(o-1)*90,0,22)}else n=290,r=340,i=68;let l=ce(Number(a.bodyScale)||1,.78,1.24),u=Math.min(e/n,t/r)*l,h=e*.5,c=t*.5-i*u+(s==="bust"?10*u:8*u);return{cx:h,cy:c,scale:u,framing:s}}function Ls(e){let t=e.genderStyle==="feminine",a=e.genderStyle==="masculine",s=ce(Number(e.headScale)||1,.82,1.25),n=(t?50.5:a?54:52.2)*ce(e.headWidth??1,.76,1.28)*s,r=66*ce(e.headHeight??1,.82,1.22)*s,i=n*ce(e.cheekboneWidth??1,.82,1.24),l=(t?36.5:a?43.5:40)*ce(e.jawWidth??1,.7,1.32)*s,u=(55+(e.chinLength??0)*22)*s,h=(t?16.8:a?21.5:19)*ce(e.neckWidth??1,.68,1.38),c=34*ce(e.neckLength??1,.72,1.4),o=44+c,d=(t?68:a?82:75)*ce(e.shoulderWidth??1,.68,1.45),p=13+ce(e.shoulderSlope??.08,-.4,.5)*24,m=128*ce(e.torsoLength??1,.78,1.32),f=(t?52:a?62:57)*ce(e.chestWidth??1,.68,1.42),g=(t?41:a?53:47)*ce(e.waistWidth??1,.55,1.42),E=(t?55:a?56:55)*ce(e.hipWidth??1,.68,1.42),T=(t?14.5:a?18:16.2)*ce(e.armThickness??1,.68,1.45);return{isFem:t,isMasc:a,headScale:s,headW:n,headH:r,cheekW:i,jawW:l,chinBaseY:u,neckHalfW:h,neckLen:c,shoulderY:o,shoulderHalfW:d,shoulderDrop:p,torsoLen:m,chestHalfW:f,waistHalfW:g,hipHalfW:E,armThick:T}}function bi(e,t,a){let{cx:s,cy:n,scale:r}=ks(e,t,a),i=Ls(a),l=(h,c)=>({x:s+h*r,y:n+c*r}),u=[{id:"crown",label:"Head Height",...l(0,-i.headH-6),axis:"y",apply(h,c,o){return{headHeight:ce((o.headHeight??1)-c/r*.009,.82,1.22)}}},{id:"temple",label:"Head Width",...l(i.headW+4,-18*i.headScale),axis:"x",mirrorX:s-(i.headW+4)*r,apply(h,c,o){return{headWidth:ce((o.headWidth??1)+h/r*.012,.78,1.25)}}},{id:"jaw",label:"Jaw Width",...l(i.jawW+3,34*i.headScale),axis:"x",mirrorX:s-(i.jawW+3)*r,apply(h,c,o){return{jawWidth:ce((o.jawWidth??1)+h/r*.014,.72,1.28)}}},{id:"chin",label:"Chin Length & Shape",...l(0,i.chinBaseY+4),axis:"xy",apply(h,c,o){return{chinLength:ce((o.chinLength??0)+c/r*.018,-.35,.45),chinRoundness:ce((o.chinRoundness??.65)+h/r*.015,.05,1)}}},{id:"eyes",label:"Eye Spacing & Size",...l(22*(a.eyeSpacing??1)*i.headScale+10,-12*i.headScale),axis:"xy",apply(h,c,o){return{eyeSpacing:ce((o.eyeSpacing??1)+h/r*.016,.8,1.24),eyeSize:ce((o.eyeSize??1)-c/r*.018,.75,1.38)}}},{id:"mouth",label:"Mouth Width & Lips",...l(21*(a.mouthWidth??1)*i.headScale+4,31*i.headScale),axis:"xy",apply(h,c,o){return{mouthWidth:ce((o.mouthWidth??1)+h/r*.018,.76,1.3),lipFullness:ce((o.lipFullness??1)+c/r*.022,.65,1.5)}}},{id:"neck",label:"Neck Width & Length",...l(i.neckHalfW+3,44+i.neckLen*.48),axis:"xy",mirrorX:s-(i.neckHalfW+3)*r,apply(h,c,o){return{neckWidth:ce((o.neckWidth??1)+h/r*.018,.7,1.35),neckLength:ce((o.neckLength??1)+c/r*.015,.75,1.35)}}},{id:"shoulder",label:"Shoulders (Width & Slope)",...l(i.shoulderHalfW,i.shoulderY+i.shoulderDrop),axis:"xy",mirrorX:s-i.shoulderHalfW*r,apply(h,c,o){return{shoulderWidth:ce((o.shoulderWidth??1)+h/r*.01,.7,1.42),shoulderSlope:ce((o.shoulderSlope??.08)+c/r*.014,-.35,.45)}}}];return u.push({id:"brow",label:"Brow Arch & Thickness",...l(-(21.5*(a.eyeSpacing??1)*i.headScale+6),-(27+(a.browArch??.2)*9)*i.headScale),axis:"xy",apply(h,c,o){return{browArch:ce((o.browArch??.2)-c/r*.03,-.2,.55),browThickness:ce((o.browThickness??1)-h/r*.03,.5,1.6)}}},{id:"nose",label:"Nose Length & Width",...l(-9.5*(a.noseWidth??1)*i.headScale,10.2*(a.noseLength??1)*i.headScale),axis:"xy",apply(h,c,o){return{noseWidth:ce((o.noseWidth??1)-h/r*.03,.74,1.32),noseLength:ce((o.noseLength??1)+c/r*.03,.78,1.26)}}}),a.framing!=="bust"&&u.push({id:"hips",label:"Hip Width",...l(i.hipHalfW,i.shoulderY+i.torsoLen*1.06),axis:"x",mirrorX:s-i.hipHalfW*r,apply(h,c,o){return{hipWidth:ce((o.hipWidth??1)+h/r*.013,.7,1.38)}}},{id:"chest",label:"Chest / Bust Width",...l(i.chestHalfW,i.shoulderY+i.torsoLen*.34),axis:"x",mirrorX:s-i.chestHalfW*r,apply(h,c,o){return{chestWidth:ce((o.chestWidth??1)+h/r*.012,.7,1.38)}}},{id:"waist",label:"Waist Taper & Torso Length",...l(i.waistHalfW,i.shoulderY+i.torsoLen*.7),axis:"xy",mirrorX:s-i.waistHalfW*r,apply(h,c,o){return{waistWidth:ce((o.waistWidth??1)+h/r*.013,.58,1.38),torsoLength:ce((o.torsoLength??1)+c/r*.008,.8,1.28)}}},{id:"arm",label:"Arm Build",...l(i.shoulderHalfW+i.armThick*.78,i.shoulderY+i.shoulderDrop+i.torsoLen*.42),axis:"x",mirrorX:s-(i.shoulderHalfW+i.armThick*.78)*r,apply(h,c,o){return{armThickness:ce((o.armThickness??1)+h/r*.022,.7,1.4)}}}),u.filter(h=>h.y>10&&h.y<t-10)}var Os=[[-4,1.5,.7],[5,2.5,.65],[-9,3.5,.75],[10,4,.7],[.5,4.5,.6],[-15,4.5,.8],[16,5.5,.75],[-20,6.5,.7],[21,7,.7],[-12,8,.65],[13,9,.7],[-25,9.5,.75],[26,10,.7],[-18,11,.6],[19,11.5,.65],[-6,6.5,.55],[7,7.5,.6],[-23,13,.6],[24,13.5,.6],[-29,8,.6],[30,8.5,.6],[-14,13.5,.55],[15,14,.55],[-2,0,.55],[2.5,8.5,.5],[-27,5,.55],[28,5.5,.55],[-10,11.5,.5],[11,12.5,.5],[-21,3,.55]];function gn(e,t,a,s,n){let r=s.framing==="cutout"?"cutout":s.stageShape||"card",i=2;if(e.beginPath(),r==="circle"){let o=Math.min(t,a)*.5-i;e.arc(t*.5,a*.5,Math.max(10,o),0,Math.PI*2)}else if(r==="arch"){let o=t-i*2,d=a-i*2,p=o*.5;e.moveTo(i,i+p),e.arc(t*.5,i+p,p,Math.PI,0),e.lineTo(i+o,i+d-18),e.quadraticCurveTo(i+o,i+d,i+o-18,i+d),e.lineTo(i+18,i+d),e.quadraticCurveTo(i,i+d,i,i+d-18),e.closePath()}else r==="card"?e.roundRect(i,i,t-i*2,a-i*2,Math.min(26,t*.08)):e.rect(0,0,t,a);if(e.clip(),r==="cutout"||s.bgStyle==="transparent")return;let l="#162033",u="#0b101b",h="rgba(56, 189, 248, 0.22)";switch(s.bgStyle){case"warm_cream":l="#f6efe4",u="#e3d8c6",h="rgba(217, 119, 6, 0.16)";break;case"sky_glass":l="#dcebfa",u="#b8d2ef",h="rgba(37, 99, 235, 0.18)";break;case"emerald_mist":l="#132a28",u="#091515",h="rgba(45, 212, 191, 0.22)";break;case"sunset":l="#3a2234",u="#1b121c",h="rgba(251, 146, 60, 0.24)";break;case"violet_haze":l="#2a2146",u="#120e22",h="rgba(167, 139, 250, 0.26)";break;case"mint_fresh":l="#e2f4ec",u="#bfe3d3",h="rgba(16, 185, 129, 0.18)";break;case"graphite":l="#3a3f4a",u="#1c1f26",h="rgba(226, 232, 240, 0.16)";break;case"custom":{let o=Ze(s.bgColor,[22,32,51]);l=L(le(o,1.18)),u=L(le(o,.68));let d=Ze(s.bgAccent,[56,189,248]);h=L(d,.25);break}default:break}let c=e.createLinearGradient(0,0,0,a);if(c.addColorStop(0,l),c.addColorStop(1,u),e.fillStyle=c,e.fillRect(0,0,t,a),s.haloGlow!==!1){let o=1+n.voicing*.28+n.energy*.18,d=Math.min(t,a)*.46*o,p=e.createRadialGradient(t*.5,a*.42,d*.08,t*.5,a*.42,d);p.addColorStop(0,h),p.addColorStop(1,"rgba(0,0,0,0)"),e.fillStyle=p,e.fillRect(0,0,t,a)}}function oa(e,t,a,s,n,r,i,l,u){let h=a.x-t.x,c=a.y-t.y,o=Math.hypot(h,c);e.save(),e.translate(t.x,t.y),e.rotate(Math.atan2(-h,c));let d=c>=0?1:-1,p=e.createLinearGradient(-d*s,0,d*s,0);p.addColorStop(0,r),p.addColorStop(.42,i),p.addColorStop(1,l),e.fillStyle=p,e.beginPath(),e.moveTo(-s,0),e.bezierCurveTo(-s,-s*1.3,s,-s*1.3,s,0),e.bezierCurveTo(s*1.04,o*.33,n,o*.8,n,o),e.quadraticCurveTo(0,o+n*.95,-n,o),e.bezierCurveTo(-n,o*.82,-s*1.03,o*.37,-s,0),e.closePath(),e.fill(),u&&(e.fillStyle=u,e.beginPath(),e.moveTo(-n,o-4),e.quadraticCurveTo(0,o-1,n,o-4),e.lineTo(n,o),e.quadraticCurveTo(0,o+n*.65,-n,o),e.closePath(),e.fill()),e.restore()}function Hi(e,t,a,s,n,r,i,l,u){e.save(),e.translate(t.x,t.y),e.rotate(a),e.scale(n*s,s);let h=e.createLinearGradient(-7,0,9,14);if(h.addColorStop(0,i),h.addColorStop(.58,l),h.addColorStop(1,u),e.fillStyle=h,e.strokeStyle=h,e.lineCap="round",r==="wave"){for(let[c,o,d]of[[-5,-8,21],[-1.6,-2.4,25],[2.3,3.4,24],[5.4,8.4,19]])e.lineWidth=3.8,e.beginPath(),e.moveTo(c,11),e.quadraticCurveTo((c+o)/2,18,o,d),e.stroke();e.lineWidth=4.6,e.beginPath(),e.moveTo(4,6),e.quadraticCurveTo(9,7,12,14),e.stroke()}e.beginPath(),e.moveTo(-4.4,-2),e.bezierCurveTo(-5,2,-8.4,6,-7.2,12),r==="wave"?(e.quadraticCurveTo(-1,18.2,6.8,13),e.quadraticCurveTo(9,7,5,1)):r==="point"?(e.quadraticCurveTo(-7.4,15,-5.2,16),e.lineTo(-5.1,28),e.quadraticCurveTo(-3.6,31,-1.2,28.2),e.lineTo(.5,16.2),e.quadraticCurveTo(7.5,19,7.9,12),e.quadraticCurveTo(10,8.4,5,1)):r==="thumbsup"?(e.quadraticCurveTo(-8,17,-2,17),e.lineTo(2.5,17),e.quadraticCurveTo(4,20,4,24),e.bezierCurveTo(4,29,9,27,9.2,22),e.quadraticCurveTo(11,9,5,1)):r==="present"?(e.bezierCurveTo(-6,18,-1,23,3,25),e.quadraticCurveTo(6,26,4.6,22.5),e.quadraticCurveTo(2.2,18.2,1.4,14.5),e.quadraticCurveTo(4.2,18.2,6.5,18.4),e.quadraticCurveTo(9,17.4,6.5,14),e.quadraticCurveTo(4.4,11.4,4.1,9),e.quadraticCurveTo(12,13,10.3,9.4),e.quadraticCurveTo(6.1,5.4,4.7,1)):(e.bezierCurveTo(-7.4,18,-5.3,22,-2,21),e.quadraticCurveTo(2,22,4.5,16),e.quadraticCurveTo(7,11,6.8,9),e.quadraticCurveTo(10.5,14.7,11,10.8),e.quadraticCurveTo(9.6,5.2,4.8,1)),e.lineTo(4.2,-2),e.closePath(),e.fill(),e.strokeStyle=u,e.lineWidth=1,e.beginPath(),e.moveTo(4.7,7),e.quadraticCurveTo(1.5,8,1.1,12),e.stroke(),e.restore()}function wi(e,t,a,s,n,r,i,l,u){let h=t.wardrobe||{},c=h.bottom||"trousers",o=/dress|gown|bodycon|satin|cocktail|sleeved/.test(t.outfitStyle),d=o||/skirt|tennis/.test(c),p=/shorts|briefs|^denim$/.test(c),m=o?u:Ze(h.bottomColor,_e(u,[36,28,48],.42)),f=h.legwear==="sheer"?_e(l,Ze(h.legwearColor,l),.53):l,g=h.shoes==="barefoot"?f:Ze(h.shoeColor,[63,50,64]),E=Math.PI/180;d||(e.fillStyle=L(m),e.beginPath(),e.moveTo(-a.hipHalfW,s-7),e.quadraticCurveTo(-a.hipHalfW*.83,s+11,0,s+16),e.quadraticCurveTo(a.hipHalfW*.83,s+11,a.hipHalfW,s-7),e.fill());for(let T of i<0?[-1,1]:[1,-1]){let R=T>0?"left":"right",W=(r[R+"Hip"]||0)*E,C=W-(r[R+"Knee"]||0)*E,U={x:T*a.hipHalfW*.48,y:s-13},$={x:U.x+n*Math.sin(W)*i,y:U.y+n*Math.cos(W)},ee={x:$.x+n*Math.sin(C)*i,y:$.y+n*Math.cos(C)},me=T*i>0,P=z=>[1.1,.97,.73].map(ae=>L(le(z,ae*(me?.84:1)))),k=a.hipHalfW,O=d||p?f:m;if(oa(e,U,$,k*.48,k*.32,...P(O)),oa(e,$,ee,k*.32,k*.22,...P(O)),p&&!d){let z={x:U.x+($.x-U.x)*.55,y:U.y+($.y-U.y)*.55};oa(e,U,z,k*.49,k*.4,...P(m))}let b={knee_boots:.84,heels:.43,ankle:.32,court_high_tops:.25}[h.shoes];if(b){let z={x:ee.x+($.x-ee.x)*b,y:ee.y+($.y-ee.y)*b};oa(e,z,ee,k*(.23+.09*b),k*.23,...P(g))}let w=C+(r[R+"AnkleFlex"]||0)*E,Y={x:ee.x+(i+T*.18)*k*.49,y:ee.y+6-k*.38*Math.sin(w)};oa(e,ee,Y,k*.23,k*.175,...P(g))}if(d){let T=a.hipHalfW,R=s+n*(c==="midi_skirt"||/gown/.test(t.outfitStyle)?1.36:.68),W=((r.leftHip||0)-(r.rightHip||0))*i*.14,C=e.createLinearGradient(-T,0,T,0);C.addColorStop(0,L(le(m,.78))),C.addColorStop(.48,L(m)),C.addColorStop(1,L(le(m,.69))),e.fillStyle=C,e.beginPath(),e.moveTo(-T,s-6),e.lineTo(T,s-6),e.lineTo(T*1.13+W,R),e.quadraticCurveTo(W,R+6,-T*1.13+W,R),e.closePath(),e.fill()}}function No(e,t,a,s,n,r=performance.now(),i={}){let l={...jt,...s||{}};l.headwear==="headscarf"&&(l.hairStyle="none"),e.clearRect(0,0,t,a),e.save(),gn(e,t,a,l,n);let{cx:u,cy:h,scale:c}=ks(t,a,l),o=Ls(l),d=r*.001,p=pn(n,r,i.reducedMotion),m=!!(n.guideTravel||n.tourPointing),f=m?Math.sin((p?.rootYaw||0)*Math.PI/180):0,g=96*ce(l.legLength??1,.73,1.35),E=dn(n,p),T=Ze(l.skinColor,[241,198,176]),R=ce(l.synthFinish??0,0,1),W=_e(T,[218,228,242],R*.55),C=_e(le(W,1.12,.25),[248,252,255],R*.45),U=_e(le(W,.8,.35),[118,136,166],R*.55),$=_e(le(W,.64,.45),[72,88,118],R*.55),ee=Ze(l.hairColor,[60,39,52]),me=Ze(l.hairHighlight,le(ee,1.45)),P=Ze(l.outfitPrimary,[30,47,77]),k=Ze(l.outfitSecondary,[244,246,251]),O=Ze(l.outfitAccent,[56,189,248]),b=Math.sin(d*1.9)*1.15,w=n.x||{},Y=A=>w[A]||0,z=Y("nod")*Math.sin(d*11)*3.8+Y("bow")*7.5-Y("bounce")*Math.abs(Math.sin(d*15))*2.4,ae=n.energy*2.5-n.pitchSt*.52+Math.sin(d*1.4)*.75+z,v=Math.sin(d*.82)*.015+n.pitchSt*.006*Math.cos(d*1.8)+n.lookX*.032+Y("tilt")*.095,N=ce(l.restSmile??0,-.4,1),K=ce(Y("smile")+N*.75,-.4,1.2),x=ce(Y("browIn")-ce(l.browMood??0,-1,1)*.55,-1.2,1.2),q=ce(Y("eyeWide")+ce(l.eyeOpen??0,-.5,.5),-.8,1),te=n.lookX*5.2+Y("shake")*Math.sin(d*13)*7+f*19,ne=l.headwear||"none",ye=ne==="beanie"||ne==="cap"||ne==="beret"||ne==="fedora"||ne==="chef",we=-o.headH*.56-5,Ee=()=>{ye&&(e.beginPath(),e.rect(-400,we,800,1200),e.clip())},Te=n.lookY*3,pe=n.jaw*14.2*(1-n.lipC*.55)*o.headScale,Me=o.chinBaseY+pe,We=o.shoulderHalfW+o.torsoLen*.74+30,ie=n.guideDirection?Math.min(c,t/(2*We)):c,de=u,oe=h;if(m){let A=n.guideTravel?.point??1,y=-o.headH*1.32-26,I=o.shoulderY+o.torsoLen*1.12+2*g+9,S=Math.min(t/290,a*.97/(I-y)),H=Math.min(t/(1.7*We),a/290),G=a*.98-I*S,j=a*.07-y*H;ie=S+(H-S)*A,oe=G+(j-G)*A,de-=mn(n.guideDirection)*.15*We*H*A}if(e.translate(de,oe),e.scale(ie*(1-.22*Math.abs(f)),ie),p&&!i.showSculptHandles&&(e.translate((p.rootX||0)*21+(p.rootSway||0)*44,(p.leftKnee||0)*.17),e.rotate((p.torsoLean||0)*Math.PI/420)),ne==="headscarf"){let A=Ze(l.headwearColor,[180,69,47]);e.save(),e.translate(-te*.42,ae*.65),e.rotate(v*.55);let y=e.createLinearGradient(0,-o.headH,0,o.shoulderY+30);y.addColorStop(0,L(le(A,.95))),y.addColorStop(1,L(le(A,.62))),e.fillStyle=y,e.beginPath(),e.moveTo(-o.headW-9,-14),e.bezierCurveTo(-o.headW-15,-o.headH*1.36-16,o.headW+15,-o.headH*1.36-16,o.headW+9,-14),e.bezierCurveTo(o.headW+16,30,o.shoulderHalfW*.74,o.shoulderY+2,o.shoulderHalfW*.82,o.shoulderY+22),e.lineTo(-o.shoulderHalfW*.82,o.shoulderY+22),e.bezierCurveTo(-o.shoulderHalfW*.74,o.shoulderY+2,-o.headW-16,30,-o.headW-9,-14),e.closePath(),e.fill(),e.restore()}let fe=l.hairStyle==="curly_halo"||l.hairStyle==="afro";if(l.hairStyle==="ponytail"){e.save(),e.translate(-te*.42,ae*.65),e.rotate(v*.55),Ee();let A=Math.sin(d*1.6)*1.6+Y("shake")*Math.sin(d*13-.6)*5,y=-o.headH*.58,I=o.shoulderY+34,S=e.createLinearGradient(0,y,0,I);S.addColorStop(0,L(le(ee,.95))),S.addColorStop(1,L(le(ee,.55))),e.fillStyle=S,e.beginPath(),e.moveTo(o.headW*.35,y),e.bezierCurveTo(o.headW+26,y-4,o.headW+30+A,18,o.headW+20+A,I-20),e.quadraticCurveTo(o.headW+14+A,I+4,o.headW+6+A,I),e.bezierCurveTo(o.headW+12+A*.6,26,o.headW+6,-6,o.headW*.2,y+14),e.closePath(),e.fill(),e.restore()}if(l.hairStyle==="pigtails"){e.save(),e.translate(-te*.42,ae*.65),e.rotate(v*.55),Ee();let A=Math.sin(d*1.6)*1.4+Y("shake")*Math.sin(d*13-.6)*4,y=4,I=o.shoulderY+30;for(let S of[-1,1]){let H=S*(o.headW-3),G=e.createLinearGradient(0,y-10,0,I);G.addColorStop(0,L(le(ee,1.02))),G.addColorStop(1,L(le(ee,.58))),e.fillStyle=G,e.beginPath(),e.moveTo(H,y-12),e.bezierCurveTo(H+S*34,y-12,H+S*40+A,I-36,H+S*24+A,I-6),e.quadraticCurveTo(H+S*15+A,I+7,H+S*6+A,I-8),e.bezierCurveTo(H+S*12,I-40,H+S*5,y+24,H-S*3,y+10),e.closePath(),e.fill(),e.fillStyle=L(O),e.beginPath(),e.ellipse(H+S*12.5,y+3,4.4,7,S*.45,0,Math.PI*2),e.fill()}e.restore()}if(l.hairStyle==="long_waves"||l.hairStyle==="shoulder_lob"||l.hairStyle==="sleek_bob"||l.hairStyle==="long_straight"||l.hairStyle==="braids"||fe){e.save(),e.translate(-te*.42,ae*.65),e.rotate(v*.55),Ee();let A=l.hairStyle==="braids"?36:l.hairStyle==="long_straight"?o.shoulderY+66:l.hairStyle==="long_waves"?o.shoulderY+46:l.hairStyle==="shoulder_lob"?o.shoulderY+18:fe?42:48,y=l.hairStyle==="afro"?38:l.hairStyle==="curly_halo"?24:l.hairStyle==="long_waves"?17:l.hairStyle==="long_straight"?7:11,I=e.createLinearGradient(0,-o.headH-16,0,A);if(I.addColorStop(0,L(le(ee,1.05))),I.addColorStop(.6,L(le(ee,.75))),I.addColorStop(1,L(le(ee,.48))),e.fillStyle=I,e.beginPath(),fe){let S=l.hairStyle==="afro",H=o.headW+y,G=o.headH*.92+(S?30:16),j=S?-22:-14,ue=S?24:18;e.moveTo(H,j);for(let Ce=0;Ce<ue;Ce++){let Qe=(Ce+1)*2*Math.PI/ue,at=(Ce+.5)*2*Math.PI/ue,ft=5+2*Math.sin(Ce*2.4);e.quadraticCurveTo((H+ft)*Math.cos(at),j+(G+ft)*Math.sin(at),H*Math.cos(Qe),j+G*Math.sin(Qe))}e.closePath()}else e.moveTo(-o.headW-9,-12),e.bezierCurveTo(-o.headW-15,-o.headH-20,o.headW+15,-o.headH-20,o.headW+9,-12),l.hairStyle==="long_waves"?(e.bezierCurveTo(o.headW+24,24,o.headW+1,39,o.headW+12,65),e.bezierCurveTo(o.headW+26,94,o.headW+4,A-9,o.headW+10,A),e.quadraticCurveTo(o.headW-6,A-2,o.headW-6,A-21)):e.bezierCurveTo(o.headW+y+4,34,o.headW+y,A-9,o.headW-1,A),e.quadraticCurveTo(1,A+10,-o.headW+1,A-2),e.bezierCurveTo(-o.headW-y,A-16,-o.headW-y-4,34,-o.headW-9,-12),e.closePath();if(e.fill(),!fe){e.clip(),e.fillStyle=L(_e(ee,me,.37),.66);for(let S of[-1,1])e.beginPath(),e.moveTo(S*(o.headW-9),-o.headH+6),e.bezierCurveTo(S*(o.headW+35),4,S*(o.headW-3),A*.5,S*(o.headW+9),A-3),e.bezierCurveTo(S*(o.headW-13),A*.56,S*(o.headW+25),2,S*(o.headW-9),-o.headH+6),e.fill()}e.restore()}let D=o.shoulderY+b*.65,J=D+o.shoulderDrop-Y("shrug")*10,V=D+o.torsoLen*.68,se=D+o.torsoLen*1.12;m&&wi(e,l,o,se,g,p||{},f,W,P);let he=e.createLinearGradient(-o.neckHalfW-8,42,o.neckHalfW+8,D+16);if(he.addColorStop(0,L(U)),he.addColorStop(.36,L(C)),he.addColorStop(.72,L(W)),he.addColorStop(1,L($)),e.fillStyle=he,e.beginPath(),e.moveTo(-o.neckHalfW,34),e.quadraticCurveTo(-o.neckHalfW-1,D-6,-o.neckHalfW-24,D+18),e.lineTo(o.neckHalfW+24,D+18),e.quadraticCurveTo(o.neckHalfW+1,D-6,o.neckHalfW,34),e.closePath(),e.fill(),R>.35){e.strokeStyle=L(O,.42*R),e.lineWidth=1.2;for(let A of[49,59])e.beginPath(),e.moveTo(-o.neckHalfW*.92,A),e.quadraticCurveTo(0,A+3.5,o.neckHalfW*.92,A),e.stroke()}let Z=e.createRadialGradient(te*.5,51+ae,4,te*.3,56+ae,o.neckHalfW*1.48);Z.addColorStop(0,"rgba(38, 18, 16, 0.44)"),Z.addColorStop(1,"rgba(38, 18, 16, 0)"),e.fillStyle=Z,e.beginPath(),e.ellipse(te*.35,55+ae,o.neckHalfW*1.28,15+pe*.25,0,0,Math.PI*2),e.fill();let X=l.outfitStyle||"blazer",ge=["tee","polo","scoop","apron","rugby_shirt"].includes(X),Oe=X==="vest"?k:P,ke=[L(le(Oe,1.13)),L(Oe),L(le(Oe,.72))],be=[L(C),L(W),L(U)],Le=L(_e(Oe,O,.32)),ve=n.energy*5.5+Math.max(0,n.pitchSt)*.7,Ge=p&&n.bodyMotion&&!n.guideTravel&&r<n.bodyMotion.end,Ye=Ge&&n.bodyMotion.id==="wave",ze=m&&E?.side===1?-1:1,qe=[];for(let A of[-1,1]){let y=o.armThick,I={x:A*(o.shoulderHalfW-y*.4),y:J+y*.68},S={x:A*(o.shoulderHalfW+y*.5),y:D+o.torsoLen*.59},H={x:A*(o.hipHalfW+y*.75),y:se-18},G="relaxed",j=0;if(l.posture==="presenter"&&A===1?(H.x=o.chestHalfW*.68,H.y=V-17-ve,j=.12,G="present"):l.posture==="confident"?(S.x=A*(o.waistHalfW+y*.42),S.y=D+o.torsoLen*.56,H.x=-A*o.chestHalfW*.27,H.y=D+o.torsoLen*.43+y*(A<0?-.6:.34)):l.posture==="welcoming"&&(H.x=A*(o.chestHalfW+y*1.52),H.y-=3+ve*.6),A===ze&&!n.guideTravel&&(Ye||n.emote==="thumbsup")){let ue=Ye?ce((p.rightArmLift||0)/74,0,1):Y("thumbUp"),Ce=Ye&&p.rightWristBend||0,Qe=ce(t/(2*ie)-Math.abs(I.x)-32,6,o.torsoLen*.21);S.x+=(I.x+A*Qe-S.x)*ue,S.y+=(I.y+o.torsoLen*.19-S.y)*ue,H.x+=(I.x+A*(Qe*.9+Ce*.24)-H.x)*ue,H.y+=(I.y-o.torsoLen*.26-H.y)*ue,j=Ce*Math.PI/180,G=Ye?"wave":"thumbsup"}else if((Ge||n.guideTravel)&&!Ye){G="relaxed";let ue=A===1?"right":"left",Ce=Math.PI/180,Qe=(p[ue+"ArmLift"]||0)*Ce,at=(p[ue+"Shoulder"]||0)*Ce,ft=(p[ue+"Elbow"]||0)*Ce,wt=o.torsoLen*.43;if(S.x=I.x+A*wt*Math.sin(Qe+.13),S.y=I.y+wt*Math.cos(Qe)*Math.cos(at),H.x=S.x+A*wt*.87*Math.sin(Qe+ft*.36),H.y=S.y+wt*.87*Math.cos(Qe+ft*.36)*Math.cos(at+ft),n.guideTravel){let Za=f*wt*Math.sin(at);S.x+=Za,H.x+=Za+f*wt*.87*Math.sin(at+ft)}j=(p[ue+"WristBend"]||0)*Ce}if(E?.side===A){let ue=o.torsoLen*.72,Ce=E.elevation,Qe=I.x+A*ue*.48*Math.cos(Ce-.25),at=I.y-ue*.48*Math.sin(Ce-.25);S.x+=(Qe-S.x)*E.weight,S.y+=(at-S.y)*E.weight,H.x+=(Qe+A*ue*.52*Math.cos(Ce+.2)-H.x)*E.weight,H.y+=(at-ue*.52*Math.sin(Ce+.2)-H.y)*E.weight,j=0,G=m?"point":"present"}if(ge){let ue={x:I.x*.56+S.x*.44,y:I.y*.56+S.y*.44};oa(e,ue,S,y*.66,y*.56,...be),oa(e,I,ue,y*.9,y*.8,...ke,X==="rugby_shirt"?L(O):Le)}else oa(e,I,S,y*.88,y*.71,...ke),X==="track_jacket"&&(e.strokeStyle=L(O),e.lineWidth=y*.19,e.beginPath(),e.moveTo(I.x+A*y*.46,I.y),e.lineTo(S.x+A*y*.39,S.y),e.stroke());qe.push({elbow:S,wrist:H,dir:A,wristBend:j,gesture:G})}let Se=e.createLinearGradient(-o.shoulderHalfW,D,o.shoulderHalfW,se);Se.addColorStop(0,L(le(P,1.16))),Se.addColorStop(.48,L(P)),Se.addColorStop(1,L(le(P,.66)));let Ue=["blazer","suit_tie","vest","cardigan","jacket"].includes(X),$e=o.shoulderHalfW*(X==="vest"?.83:.98),Q=A=>D+(V-D)*A/1.57,dt=Q(Ue?2.1:X==="field_overshirt"?1.96:1.57);if(e.fillStyle=Se,e.beginPath(),e.moveTo(-o.neckHalfW-4,D-3),e.quadraticCurveTo(-$e*.79,D-2,-$e,J),e.quadraticCurveTo(-$e,J+15,-o.chestHalfW,D+o.torsoLen*.32),e.bezierCurveTo(-o.chestHalfW+2,D+o.torsoLen*.5,-o.waistHalfW,V-12,-o.waistHalfW,V),e.quadraticCurveTo(-o.waistHalfW,(V+se)*.5,-o.hipHalfW,se),e.lineTo(o.hipHalfW,se),e.quadraticCurveTo(o.waistHalfW,(V+se)*.5,o.waistHalfW,V),e.bezierCurveTo(o.waistHalfW,V-12,o.chestHalfW-2,D+o.torsoLen*.5,o.chestHalfW,D+o.torsoLen*.32),e.quadraticCurveTo($e,J+15,$e,J),e.quadraticCurveTo($e*.79,D-2,o.neckHalfW+4,D-3),e.quadraticCurveTo(0,D+14,-o.neckHalfW-4,D-3),e.closePath(),e.fill(),e.strokeStyle="rgba(255, 255, 255, 0.14)",e.lineWidth=1.3,e.stroke(),X!=="apron"&&fn.some(({id:A})=>A===X)){let A=Ze(l.wardrobe?.bottomColor,_e(P,[36,28,48],.42)),y=Ze(l.wardrobe?.bottomAccent,O),I=Math.max(o.hipHalfW,o.waistHalfW)+2;e.save(),e.clip(),e.fillStyle=L(A),e.fillRect(-I,dt,I*2,se-dt),!Ue&&X!=="field_overshirt"&&(e.fillStyle=L(_e(A,y,.22)),e.fillRect(-I,V,I*2,Q(1.7)-V)),e.restore()}function Tt(A,y,I,S){let H=D+2,G=2*Q(y)-H;e.fillStyle=he,e.beginPath(),e.moveTo(-A,H),e.quadraticCurveTo(-o.neckHalfW-6,D-1,-o.neckHalfW,D-5),e.lineTo(o.neckHalfW,D-5),e.quadraticCurveTo(o.neckHalfW+6,D-1,A,H),e.quadraticCurveTo(0,G,-A,H),e.closePath(),e.fill(),e.strokeStyle=I,e.lineWidth=S,e.beginPath(),e.moveTo(-A,H),e.quadraticCurveTo(0,G,A,H),e.stroke()}if(["rugby_shirt","track_jacket","field_overshirt"].includes(X)){e.save(),e.clip();let A=o.shoulderHalfW+8,y=L(O),I=L(_e(P,k,.32));if(X==="rugby_shirt"){e.fillStyle=y;for(let S of[.43,1.04]){let H=Q(S);e.fillRect(-A,H,2*A,Q(S+.26)-H),e.fillRect(-A,Q(S+.3),2*A,1.6)}}else if(X==="track_jacket"){e.strokeStyle=y,e.lineWidth=Q(.135)-D,e.beginPath();let S=o.shoulderHalfW*.85;e.moveTo(-S,Q(.38)),e.quadraticCurveTo(0,Q(1.16),S,Q(.38)),e.stroke(),e.fillStyle=L(le(P,.6)),e.fillRect(-1.8,D,3.6,V-D),e.fillStyle=L(_e(O,[179,183,189],.42)),e.fillRect(-.8,D,1.6,V-D),e.fillStyle=y,e.fillRect(-1.9,Q(.31),3.8,6),e.fillStyle=L(_e(P,[51,45,67],.35)),e.fillRect(-A,Q(1.47),2*A,V-Q(1.47))}else{let S=o.chestHalfW*.52,H=Q(.62);e.fillStyle=I,e.fillRect(-2.8,D,5.6,dt-D);for(let G of[-1,1]){let j=G*o.chestHalfW*.54-S*.5;e.fillStyle=L(_e(P,O,.2)),e.beginPath(),e.roundRect(j,H,S,o.torsoLen*.17,[0,0,4,4]),e.fill(),e.fillStyle=L(le(P,.65)),e.fillRect(j-.7,H,S+1.4,4.5)}e.fillStyle=L(_e(P,[48,40,61],.5));for(let G=0;G<5;G++)e.beginPath(),e.arc(0,D+o.torsoLen*(.16+G*.135),1.9,0,Math.PI*2),e.fill()}if(X!=="track_jacket"){e.fillStyle=X==="rugby_shirt"?L(k):I;for(let S of[-1,1])e.beginPath(),e.moveTo(S*1.8,D+5),e.lineTo(S*(o.neckHalfW+5),D-3),e.lineTo(S*(o.neckHalfW+15),Q(.15)),e.lineTo(S*o.neckHalfW*.98,Q(.31)),e.closePath(),e.fill()}if(e.restore(),X==="rugby_shirt"){e.fillStyle=L(_e(P,O,.65)),e.fillRect(-2.8,Q(.09),5.6,Q(.5)-Q(.09)),e.fillStyle=y;for(let S of[.24,.37])e.beginPath(),e.arc(0,Q(S),1.2,0,Math.PI*2),e.fill()}else X==="track_jacket"&&(e.strokeStyle=y,e.lineWidth=2,e.beginPath(),e.moveTo(-o.neckHalfW-2,D-3),e.quadraticCurveTo(0,D+7,o.neckHalfW+2,D-3),e.stroke())}else if(Ue){let A=Q(X==="suit_tie"?1.31:1.08),y=o.chestHalfW*.5,I=L(_e(P,O,X==="jacket"?.58:.17));if(e.beginPath(),e.moveTo(-o.neckHalfW,D-4),e.quadraticCurveTo(-y*.99,D+3,-y,D+10),e.lineTo(0,A),e.lineTo(y,D+10),e.quadraticCurveTo(y*.99,D+3,o.neckHalfW,D-4),e.quadraticCurveTo(0,D+4,-o.neckHalfW,D-4),e.closePath(),e.fillStyle=L(k),e.fill(),e.strokeStyle=I,e.lineWidth=X==="cardigan"?3:1.5,e.lineJoin="round",e.stroke(),e.beginPath(),e.moveTo(0,A),e.lineTo(0,dt),e.stroke(),X==="blazer"||X==="suit_tie"){e.fillStyle=L(_e(P,[214,212,231],.16));for(let S of[-1,1])e.beginPath(),e.moveTo(S*o.neckHalfW,D-4),e.lineTo(S*(y+13),Q(.2)),e.lineTo(S*(y+4),Q(.31)),e.lineTo(S*(y+11),Q(.37)),e.lineTo(0,A),e.lineTo(S*y,D+10),e.closePath(),e.fill()}if(X==="suit_tie"&&l.neckwear!=="bowtie")e.fillStyle=L(O),e.beginPath(),e.moveTo(-5.8,Q(.12)),e.lineTo(5.8,Q(.12)),e.lineTo(3.5,Q(.26)),e.lineTo(6.2,Q(1.11)),e.lineTo(0,Q(1.23)),e.lineTo(-6.2,Q(1.11)),e.lineTo(-3.5,Q(.26)),e.closePath(),e.fill();else if(X==="cardigan"){e.fillStyle=L(O);for(let S of[1.12,1.45,1.78])e.beginPath(),e.arc(.8,Q(S),2.3,0,Math.PI*2),e.fill()}else if(X==="jacket"){e.strokeStyle=L(O),e.lineWidth=1.3;for(let S=Q(.42);S<dt;S+=4){let H=y*Math.max(0,(A-S)/(A-D-10));for(let G of[-1,1])e.beginPath(),e.moveTo(G*H,S),e.lineTo(G*(H+2.2),S+.8),e.stroke()}}}else if(X==="turtleneck"||X==="hoodie"){let A=X==="hoodie",y=o.neckHalfW*(A?1.45:1.03),I=Q(A?-.15:-.24);if(e.fillStyle=Se,e.beginPath(),e.moveTo(-y,I),e.quadraticCurveTo(0,I+3.5,y,I),e.lineTo(y+(A?7:1),Q(.11)),e.quadraticCurveTo(0,Q(A?.23:.16),-y-(A?7:1),Q(.11)),e.closePath(),e.fill(),e.strokeStyle=L(le(P,1.22)),e.lineWidth=1.5,e.beginPath(),e.moveTo(-y,I),e.quadraticCurveTo(0,I+3.5,y,I),e.stroke(),A){for(let S of[-1,1]){let H=o.chestHalfW*.3*S;e.strokeStyle=L(k),e.lineWidth=2,e.beginPath(),e.moveTo(H*1.16,Q(.15)),e.quadraticCurveTo(H*.82,Q(.53),H,Q(.82)),e.stroke(),e.strokeStyle=L(O),e.lineWidth=2.6,e.beginPath(),e.moveTo(H*.94,Q(.71)),e.lineTo(H,Q(.82)),e.stroke()}e.fillStyle=L(_e(P,[48,40,61],.27)),e.beginPath(),e.moveTo(-o.waistHalfW*.43,Q(1.16)),e.lineTo(o.waistHalfW*.43,Q(1.16)),e.lineTo(o.waistHalfW*.7,Q(1.38)),e.lineTo(o.waistHalfW*.7,V),e.lineTo(-o.waistHalfW*.7,V),e.lineTo(-o.waistHalfW*.7,Q(1.38)),e.closePath(),e.fill()}}else if(X==="sweater")Tt(o.neckHalfW+2,.1,L(le(P,1.16)),3.2);else if(X==="polo"||X==="shirt"){let A=X==="shirt";e.fillStyle=L(_e(P,[48,40,61],.27)),e.fillRect(-1.9,Q(.19),3.8,Q(A?1.57:.81)-Q(.19)),e.fillStyle=L(k);for(let I of A?[.46,.71,.96,1.21,1.46]:[.46,.69])e.beginPath(),e.arc(0,Q(I),1.55,0,Math.PI*2),e.fill();A&&(e.fillStyle=L(_e(P,k,.2)),e.beginPath(),e.moveTo(-o.chestHalfW*.7,Q(.61)),e.lineTo(-o.chestHalfW*.33,Q(.61)),e.lineTo(-o.chestHalfW*.34,Q(.84)),e.lineTo(-o.chestHalfW*.5,Q(.91)),e.lineTo(-o.chestHalfW*.68,Q(.84)),e.closePath(),e.fill());let y=_e(P,O,.15);e.fillStyle=L(y),e.strokeStyle=L(_e(y,O,.65)),e.lineWidth=1;for(let I of[-1,1])e.beginPath(),e.moveTo(0,Q(.17)),e.lineTo(I*o.neckHalfW*.87,D-3),e.quadraticCurveTo(I*o.neckHalfW*1.68,D-1,I*o.chestHalfW*.64,Q(.17)),e.lineTo(I*o.chestHalfW*.42,Q(.34)),e.closePath(),e.fill(),e.beginPath(),e.moveTo(I*o.chestHalfW*.64,Q(.17)),e.lineTo(I*o.chestHalfW*.42,Q(.34)),e.stroke()}else if(X==="scoop"){let A=Math.min(o.shoulderHalfW*.79,o.chestHalfW*.81);Tt(A,.56,L(le(P,1.22)),2),e.strokeStyle=L($,.22),e.lineWidth=1.1;for(let y of[-1,1])e.beginPath(),e.moveTo(y*6,D+12),e.quadraticCurveTo(y*16,D+8.5,y*(A-5),D+6),e.stroke()}else if(X==="apron"){Tt(o.neckHalfW+8,.26,L(le(P,.84)),2);let A=Q(.48),y=o.chestHalfW*.5;e.strokeStyle=L(k),e.lineWidth=4.8,e.lineCap="round";for(let H of[-1,1])e.beginPath(),e.moveTo(H*(o.neckHalfW+2),D-1),e.lineTo(H*(y-3),A+2),e.stroke();let I=e.createLinearGradient(0,A,0,se);I.addColorStop(0,L(k)),I.addColorStop(1,L(le(k,.8))),e.fillStyle=I,e.beginPath(),e.moveTo(-y,A),e.lineTo(y,A),e.quadraticCurveTo(y+4,V-10,o.waistHalfW+1,V+2),e.lineTo(o.hipHalfW,se),e.lineTo(-o.hipHalfW,se),e.lineTo(-o.waistHalfW-1,V+2),e.quadraticCurveTo(-y-4,V-10,-y,A),e.closePath(),e.fill();let S=o.chestHalfW*.3;e.fillStyle=L(_e(k,P,.22)),e.beginPath(),e.moveTo(-S,Q(.77)),e.lineTo(S,Q(.77)),e.lineTo(S*.96,Q(1.02)),e.lineTo(S*.7,Q(1.11)),e.lineTo(-S*.7,Q(1.11)),e.lineTo(-S*.96,Q(1.02)),e.closePath(),e.fill(),e.fillStyle=L(O),e.beginPath(),e.rect(-S,Q(.78),S*2,Q(.82)-Q(.78)),e.fill()}else X==="tee"?(Tt(o.neckHalfW+8,.26,L(le(P,.78)),2.5),e.fillStyle=L(O,.94),e.beginPath(),e.arc(0,Q(.78),10.5,0,Math.PI*2),e.fill(),e.fillStyle=L(k,.92),e.beginPath(),e.arc(0,Q(.78),4.6,0,Math.PI*2),e.fill()):X==="cyber"&&(e.strokeStyle=L(O),e.lineWidth=2.4,e.beginPath(),e.moveTo(-o.chestHalfW*.7,Q(.32)),e.lineTo(-o.chestHalfW*.2,Q(.6)),e.lineTo(o.chestHalfW*.2,Q(.6)),e.lineTo(o.chestHalfW*.7,Q(.32)),e.stroke(),e.fillStyle=L(_e(P,O,.44)),e.beginPath(),e.arc(0,Q(.6),5.6,0,Math.PI*2),e.fill(),e.fillStyle=L(O,.85+n.voicing*.15),e.beginPath(),e.arc(0,Q(.6),3.2,0,Math.PI*2),e.fill());l.nameBadge&&X!=="cyber"&&X!=="apron"&&(e.fillStyle=L(O),e.beginPath(),e.roundRect(o.chestHalfW*.37,Q(.52),o.chestHalfW*.31,Q(.62)-Q(.52),1.9),e.fill());let It=l.brooch||"none";if(It!=="none"&&X!=="cyber"){let A=Ze(l.broochColor,[230,195,92]),y=-o.chestHalfW*.4,I=D+29;if(e.fillStyle=L(A),e.strokeStyle=L(le(A,.62),.8),e.lineWidth=.8,e.beginPath(),It==="star"){for(let S=0;S<10;S++){let H=S%2?2.9:6.6,G=S/10*Math.PI*2-Math.PI/2;e[S?"lineTo":"moveTo"](y+Math.cos(G)*H,I+Math.sin(G)*H)}e.closePath()}else if(It==="heart")e.moveTo(y,I+5.8),e.bezierCurveTo(y-9.5,I-.5,y-4.4,I-7.6,y,I-2.6),e.bezierCurveTo(y+4.4,I-7.6,y+9.5,I-.5,y,I+5.8);else if(It==="flower")for(let S=0;S<5;S++){let H=S/5*Math.PI*2-Math.PI/2;e.moveTo(y+Math.cos(H)*3.9+3,I+Math.sin(H)*3.9),e.arc(y+Math.cos(H)*3.9,I+Math.sin(H)*3.9,3,0,Math.PI*2)}else e.arc(y,I,4.8,0,Math.PI*2);e.fill(),e.stroke(),e.fillStyle=It==="flower"?L(le(A,.6)):"rgba(255, 255, 255, 0.55)",e.beginPath(),e.arc(It==="flower"?y:y-1.4,It==="flower"?I:I-1.6,It==="flower"?2.2:1.2,0,Math.PI*2),e.fill()}let Kt=l.neckwear||"none";if(Kt!=="none"){let A=Ze(l.neckwearColor,[217,164,65]);if(Kt==="necklace")e.strokeStyle=L(A),e.lineWidth=1.2,e.beginPath(),e.moveTo(-o.neckHalfW+1.5,D-6),e.quadraticCurveTo(0,D+19,o.neckHalfW-1.5,D-6),e.stroke(),e.fillStyle=L(A),e.beginPath(),e.moveTo(0,D+9),e.quadraticCurveTo(4.4,D+14.5,0,D+18.5),e.quadraticCurveTo(-4.4,D+14.5,0,D+9),e.fill(),e.fillStyle="rgba(255, 255, 255, 0.6)",e.beginPath(),e.arc(-1,D+12.6,1,0,Math.PI*2),e.fill();else if(Kt==="bowtie"){e.fillStyle=L(A);for(let y of[-1,1])e.beginPath(),e.moveTo(y*2,D+5.5),e.quadraticCurveTo(y*9,D-3.5,y*15,D-.5),e.lineTo(y*15,D+12),e.quadraticCurveTo(y*9,D+14.5,y*2,D+6.5),e.closePath(),e.fill();e.fillStyle=L(le(A,.74)),e.beginPath(),e.roundRect(-3.2,D+1.2,6.4,9.6,2.4),e.fill()}else if(Kt==="scarf"){let y=e.createLinearGradient(0,D-22,0,D+12);y.addColorStop(0,L(le(A,1.16))),y.addColorStop(1,L(le(A,.78))),e.fillStyle=y,e.beginPath(),e.moveTo(-o.neckHalfW-9,D-13),e.quadraticCurveTo(0,D-23,o.neckHalfW+9,D-13),e.quadraticCurveTo(o.neckHalfW+14,D+1,o.neckHalfW+6,D+9),e.quadraticCurveTo(0,D+19,-o.neckHalfW-6,D+9),e.quadraticCurveTo(-o.neckHalfW-14,D+1,-o.neckHalfW-9,D-13),e.closePath(),e.fill(),e.fillStyle=L(le(A,.88)),e.beginPath(),e.moveTo(4,D+8),e.lineTo(17,D+6),e.lineTo(21,D+52),e.lineTo(8,D+54),e.closePath(),e.fill(),e.strokeStyle=L(le(A,.62),.7),e.lineWidth=1;for(let I of[D-6,D+2])e.beginPath(),e.moveTo(-o.neckHalfW-7,I),e.quadraticCurveTo(0,I+8,o.neckHalfW+7,I),e.stroke()}else if(Kt==="lanyard"){let y=D+56;e.strokeStyle=L(A),e.lineWidth=2.4,e.lineCap="round";for(let I of[-1,1])e.beginPath(),e.moveTo(I*(o.neckHalfW+1),D-2),e.lineTo(0,y),e.stroke();e.fillStyle="#f8fafc",e.strokeStyle="rgba(15, 23, 42, 0.28)",e.lineWidth=.9,e.beginPath(),e.roundRect(-10,y-2,20,26,2.6),e.fill(),e.stroke(),e.fillStyle=L(A),e.fillRect(-10,y-2,20,6),e.fillStyle=L(W),e.beginPath(),e.arc(0,y+10,3.4,0,Math.PI*2),e.fill(),e.fillStyle="rgba(15, 23, 42, 0.5)",e.fillRect(-6,y+16.5,12,1.6),e.fillRect(-4,y+19.6,8,1.4)}}if(l.hairStyle==="braids"){e.save(),Ee();for(let A of[-1,1]){let y=A*(o.headW-1.5)-te*.3,I=8,S=D+54,H=Math.max(8,Math.round((S-I)/8.5));for(let j=0;j<H;j++){let ue=j/(H-1),Ce=I+(S-I)*ue,Qe=y+A*Math.sin(ue*2.2)*5+Math.sin(d*1.5+ue*3)*.6,at=8.4-ue*2.6,ft=(j%2?1:-1)*.62;e.fillStyle=L(le(ee,j%2?.8:1.08)),e.beginPath(),e.ellipse(Qe+(j%2?1.4:-1.4),Ce,at*.82,at*1.12,ft,0,Math.PI*2),e.fill(),e.strokeStyle=L(le(ee,.56),.55),e.lineWidth=.8,e.stroke()}let G=y+A*Math.sin(2.2)*5;e.fillStyle=L(O),e.beginPath(),e.roundRect(G-4,S+1,8,4,2),e.fill(),e.fillStyle=L(le(ee,.9)),e.beginPath(),e.moveTo(G-3.4,S+5),e.quadraticCurveTo(G,S+17,G+3.4,S+5),e.fill()}e.restore()}for(let{elbow:A,wrist:y,dir:I,wristBend:S,gesture:H}of qe){let G=o.armThick,j=Math.atan2(A.x-y.x,y.y-A.y)+S,ue=ce(G/15,.78,1.28);oa(e,A,y,G*(ge?.57:.71),G*(ge?.32:.45),...ge?be:ke,ge?null:Le),X==="track_jacket"&&(e.strokeStyle=L(O),e.lineWidth=G*.17,e.beginPath(),e.moveTo(A.x+I*G*.39,A.y),e.lineTo(y.x+I*G*.25,y.y-1),e.stroke()),Hi(e,y,j,ue,-I,H,...be)}if(e.save(),e.translate(te*.35,ae+Te*.4),e.rotate(v),["side_sweep","quiff","pixie","buzz","updo_bun","ponytail","pigtails","space_buns","mohawk"].includes(l.hairStyle)){let A=e.createLinearGradient(0,-o.headH-28,0,18);if(A.addColorStop(0,L(le(ee,1.15))),A.addColorStop(1,L(le(ee,.62))),e.fillStyle=A,e.save(),Ee(),l.hairStyle==="updo_bun"&&(e.beginPath(),e.arc(-te*.35,-o.headH-12,20*o.headScale,0,Math.PI*2),e.fill()),l.hairStyle==="space_buns")for(let I of[-1,1])e.beginPath(),e.arc(I*o.headW*.7-te*.35,-o.headH-8,15*o.headScale,0,Math.PI*2),e.fill();let y=l.hairStyle==="buzz"||l.hairStyle==="mohawk"?2.2:5.5;e.beginPath(),e.moveTo(-o.headW-y,-10),e.bezierCurveTo(-o.headW-y-4,-o.headH-14,o.headW+y+4,-o.headH-14,o.headW+y,-10),e.lineTo(o.headW-2,16),e.lineTo(-o.headW+2,16),e.closePath(),e.fill(),e.restore()}let Ae=ce(l.earSize??1,.65,1.45)*o.headScale;for(let A of[-1,1]){let y=A*(o.headW-.5)-te*.42,I=-2;if(l.earStyle==="cyber"){e.fillStyle=L(P),e.strokeStyle=L(O,.85),e.lineWidth=1.6,e.beginPath(),e.roundRect(y-5*Ae,I-14*Ae,10*Ae,28*Ae,4*Ae),e.fill(),e.stroke();continue}let S=e.createLinearGradient(y,I-16*Ae,y,I+15*Ae);S.addColorStop(0,L(C)),S.addColorStop(1,L(U)),e.fillStyle=S,e.beginPath(),l.earStyle==="pointed"?(e.moveTo(y-A*4*Ae,I-11*Ae),e.quadraticCurveTo(y+A*15*Ae,I-22*Ae,y+A*13*Ae,I-4*Ae),e.quadraticCurveTo(y+A*8*Ae,I+14*Ae,y-A*3*Ae,I+14*Ae),e.closePath()):e.ellipse(y,I,8.5*Ae,15.8*Ae,A*-.09,0,Math.PI*2),e.fill(),e.fillStyle=L($,.34),e.beginPath(),e.ellipse(y-A*1.2*Ae,I+1,4*Ae,8.8*Ae,A*-.08,0,Math.PI*2),e.fill()}let ua=e.createRadialGradient(-14+te*.3,-26*o.headScale,8,0,6,o.headH*1.48);ua.addColorStop(0,L(C)),ua.addColorStop(.54,L(W)),ua.addColorStop(.88,L(U)),ua.addColorStop(1,L($));let Ya=(6+ce(l.chinRoundness??.65,0,1)*15)*o.headScale;e.fillStyle=ua,e.beginPath(),e.moveTo(-o.headW,-20*o.headScale),e.bezierCurveTo(-o.headW,-o.headH-4,o.headW,-o.headH-4,o.headW,-20*o.headScale),e.bezierCurveTo(o.cheekW+1.5,-2,o.cheekW,14*o.headScale,o.jawW+3,34*o.headScale+pe*.45),e.bezierCurveTo(o.jawW-4,48*o.headScale+pe*.78,Ya,Me-.8,0,Me+2.8),e.bezierCurveTo(-Ya,Me-.8,-o.jawW+4,48*o.headScale+pe*.78,-o.jawW-3,34*o.headScale+pe*.45),e.bezierCurveTo(-o.cheekW,14*o.headScale,-o.cheekW-1.5,-2,-o.headW,-20*o.headScale),e.closePath(),e.fill(),e.strokeStyle=L($,.28),e.lineWidth=1.25,e.stroke();let Vt=l.browColor?Ze(l.browColor,le(ee,.85)):le(ee,.85),kt=l.facialHair||"none";if(kt==="stubble"||kt==="beard"||kt==="goatee"){if(e.save(),e.clip(),e.fillStyle=L(Vt,kt==="stubble"?.22:.88),e.beginPath(),kt==="goatee")e.ellipse(te*.65,Me-9,16*o.headScale,14*o.headScale,0,0,Math.PI*2);else{let A=Math.max(o.cheekW,o.jawW)+5,y=10*o.headScale,I=28*o.headScale+pe*.3,S=te*.65,H=25*o.headScale+pe*.25;e.moveTo(-A,y),e.quadraticCurveTo(-o.jawW+6,I,S-18*o.headScale,H),e.quadraticCurveTo(S,H-3,S+18*o.headScale,H),e.quadraticCurveTo(o.jawW-6,I,A,y),e.lineTo(A,Me+5),e.lineTo(-A,Me+5)}e.fill(),e.restore()}let Ia=l.earrings||"none";if(Ia!=="none"&&l.earStyle!=="cyber"&&ne!=="headscarf"){let A=Ze(l.earringColor,[230,195,92]);for(let y of[-1,1]){let I=y*(o.headW+2.2*Ae)-te*.42,S=11.5*Ae;if(e.fillStyle=L(A),e.strokeStyle=L(A),Ia==="studs")e.beginPath(),e.arc(I,S,2.5*Ae,0,Math.PI*2),e.fill();else if(Ia==="hoops")e.lineWidth=1.7*Ae,e.beginPath(),e.arc(I+y*.8,S+6.5*Ae,6*Ae,0,Math.PI*2),e.stroke();else{let H=(n.lookX*1.8+Y("shake")*Math.sin(d*13-.8)*3)*Ae;e.lineWidth=1,e.beginPath(),e.moveTo(I,S),e.lineTo(I+H*.5,S+6*Ae),e.stroke(),e.beginPath(),e.moveTo(I+H*.5,S+5*Ae),e.quadraticCurveTo(I+H+3.6*Ae,S+12*Ae,I+H,S+14.5*Ae),e.quadraticCurveTo(I+H-3.6*Ae,S+12*Ae,I+H*.5,S+5*Ae),e.fill()}e.fillStyle="rgba(255, 255, 255, 0.55)",e.beginPath(),e.arc(I-.7*Ae,S-.7*Ae+(Ia==="drops"?11*Ae:0),.9*Ae,0,Math.PI*2),e.fill()}}let Sa=e.createRadialGradient(-10+te*.5,-34*o.headScale,2,-6+te*.4,-32*o.headScale,29*o.headScale);Sa.addColorStop(0,`rgba(255, 248, 244, ${.26+R*.22})`),Sa.addColorStop(1,"rgba(255, 248, 244, 0)"),e.fillStyle=Sa,e.beginPath(),e.ellipse(-6+te*.4,-32*o.headScale,28*o.headScale,15*o.headScale,-.1,0,Math.PI*2),e.fill(),e.save(),e.translate(te*.65,Te*.6);let zt=n.lipS*3.6+K*3.2-Y("frown")*4.4,Ua=ce(l.blushIntensity??.2,0,.65);if(Ua>.01)for(let A of[-1,1]){let y=A*29*o.headScale,I=9*o.headScale-zt*.5,S=e.createRadialGradient(y,I,2,y,I,18*o.headScale);S.addColorStop(0,`rgba(232, 104, 116, ${Ua})`),S.addColorStop(1,"rgba(232, 104, 116, 0)"),e.fillStyle=S,e.beginPath(),e.arc(y,I,18*o.headScale,0,Math.PI*2),e.fill()}let ba=ce(l.freckles??0,0,1);if(ba>.02){e.fillStyle=L(le(W,.62,.5),.2+ba*.42);let A=Math.round(Os.length*(.35+ba*.65));for(let y=0;y<A;y++){let[I,S,H]=Os[y];e.beginPath(),e.arc(I*o.headScale,S*o.headScale-zt*.3,H*o.headScale,0,Math.PI*2),e.fill()}}let pa=ce(l.ageLines??0,0,1);if(pa>.02){let A=o.headScale;e.strokeStyle=L($,.16+pa*.4),e.lineCap="round",e.lineWidth=.9+pa*.5;for(let y of[-39,-45.5])e.beginPath(),e.moveTo(-17*A,y*A),e.quadraticCurveTo(0,(y-2.2)*A,17*A,y*A),e.stroke();for(let y of[-1,1]){for(let[I,S]of[[-3,5],[0,6],[3,5]])e.beginPath(),e.moveTo(y*35.5*A,(-12+I*.5)*A),e.lineTo(y*(35.5+S)*A,(-12+I*1.5)*A),e.stroke();e.beginPath(),e.moveTo(y*13*A,-4.5*A),e.quadraticCurveTo(y*22*A,-1.5*A,y*30*A,-5*A),e.stroke(),e.beginPath(),e.moveTo(y*12*A,12*A),e.quadraticCurveTo(y*23*A,21*A-zt*.4,y*25*A,33*A-zt*.6+pe*.3),e.stroke()}}l.beautyMark&&(e.fillStyle=L(le($,.5),.82),e.beginPath(),e.arc(-17.5*o.headScale,24.5*o.headScale-zt*.5+pe*.2,1.25*o.headScale,0,Math.PI*2),e.fill());let Ca=r-n.blinkStartMs,To=Ca>=0&&Ca<145?Math.sin(Ca/145*Math.PI):0,Fe=ce(l.eyeSize??1,.75,1.38)*o.headScale,M=21.5*ce(l.eyeSpacing??1,.8,1.24)*o.headScale,re=ce(l.eyeTilt??.04,-.3,.35),Ie=ce(n.pitchSt*.85+n.energy*2.4+Y("browUp")*5.2,-2.5,8.5),Pe=ce(l.eyeshadow??0,0,1),Re=Ze(l.eyeshadowColor,[122,92,143]),Xe=Ze(l.irisColor,[59,130,166]),tt=l.irisColor2?Ze(l.irisColor2,Xe):Xe,rt=ce(l.eyeliner??0,0,1);for(let A of[-1,1]){let y=A*M,I=-12.5*o.headScale,S=A===1?Y("wink")*.94:0,H=Math.max(To,S,Y("shut")*.96),G=Math.max(.55,6.2*Fe*(1+q*.34)*(1-H*.94)),j=11.4*Fe,ue=-re*5.5,Ce=A===1?tt:Xe,Qe=e.createRadialGradient(y,I-1,2,y,I-1,15*Fe);if(Qe.addColorStop(0,L($,.18)),Qe.addColorStop(1,L($,0)),e.fillStyle=Qe,e.beginPath(),e.ellipse(y,I-1,15*Fe,11*Fe,0,0,Math.PI*2),e.fill(),Pe>.02){let nn=e.createLinearGradient(y,I-G*1.5-7.5*Fe,y,I-G*.6);nn.addColorStop(0,L(Re,0)),nn.addColorStop(1,L(Re,.3+Pe*.5)),e.fillStyle=nn,e.beginPath(),e.moveTo(y-A*(j+.5),I+.4),e.quadraticCurveTo(y-A*2,I-G*1.5-8.5*Fe,y+A*(j+3.2),I-1.2+ue),e.quadraticCurveTo(y,I-G*1.46,y-A*(j+.5),I+.4),e.closePath(),e.fill()}e.strokeStyle=L($,.36),e.lineWidth=1.05,e.beginPath(),e.moveTo(y-A*j*.92,I-2.8-G*.52),e.quadraticCurveTo(y,I-5.8-G*.85,y+A*j*.95,I-2.6-G*.52+ue*.6),e.stroke(),e.save(),e.beginPath(),e.moveTo(y-A*j,I+.6),e.quadraticCurveTo(y,I-G*1.46,y+A*j,I+.4+ue),e.quadraticCurveTo(y,I+G*1.16,y-A*j,I+.6),e.closePath();let at=e.createLinearGradient(y,I-G,y,I+G);at.addColorStop(0,"#d6dce8"),at.addColorStop(.35,"#f9fafe"),at.addColorStop(1,"#ebeff7"),e.fillStyle=at,e.fill(),e.clip();let ft=y+n.lookX*3.2*Fe,wt=I+n.lookY*2.1*Fe,Za=5.6*Fe,Io=e.createRadialGradient(ft-1.2*Fe,wt-1.4*Fe,.7*Fe,ft,wt,Za);Io.addColorStop(0,L(le(Ce,1.38))),Io.addColorStop(.68,L(Ce)),Io.addColorStop(1,L(le(Ce,.36))),e.fillStyle=Io,e.beginPath(),e.arc(ft,wt,Za,0,Math.PI*2),e.fill(),e.fillStyle="#090c14",e.beginPath(),e.arc(ft,wt,2.45*Fe,0,Math.PI*2),e.fill(),e.fillStyle="rgba(255, 255, 255, 0.95)",e.beginPath(),e.arc(ft-1.8*Fe,wt-1.9*Fe,1.45*Fe,0,Math.PI*2),e.fill(),e.fillStyle="rgba(255, 255, 255, 0.56)",e.beginPath(),e.arc(ft+1.9*Fe,wt+1.5*Fe,.78*Fe,0,Math.PI*2),e.fill(),e.restore();let So=l.lashStyle||"classic";e.strokeStyle="#17141f",e.lineWidth=(So==="lush"?2.45:So==="classic"?1.95:1.55)*Math.sqrt(Fe),e.lineCap="round",e.beginPath(),e.moveTo(y-A*(j+.3),I+.6),e.quadraticCurveTo(y,I-G*1.48,y+A*(j+(So==="lush"?1.9:.4)),I+.3+ue-(So==="lush"?1:0)),e.stroke(),rt>.02&&(e.strokeStyle=`rgba(23, 20, 31, ${.6+rt*.4})`,e.lineWidth=(1.2+rt*1.5)*Math.sqrt(Fe),e.beginPath(),e.moveTo(y+A*(j-3),I-.6+ue*.8),e.quadraticCurveTo(y+A*(j+1.5),I-.2+ue,y+A*(j+2.6+rt*3.6),I-1.4-rt*3+ue),e.stroke());let ui=ce(l.browThickness??1,.5,1.65),cs=ce(l.browArch??.2,-.2,.6)*10,eo=I-(12.8+Ie)*o.headScale,hs=3*ui*o.headScale,us=-x*3.6*o.headScale,pi=x*1.5*o.headScale;e.fillStyle=L(Vt),e.beginPath(),e.moveTo(y-A*(j+.5),eo+1.8+us),e.quadraticCurveTo(y+A*2,eo-3-cs,y+A*(j+2.4),eo+1.5+pi),e.quadraticCurveTo(y+A*2,eo-3-cs+hs,y-A*j,eo+1.8+hs*.82+us),e.closePath(),e.fill()}let qt=ce(l.noseLength??1,.76,1.28)*o.headScale,Je=ce(l.noseWidth??1,.72,1.35)*o.headScale,xe=10.2*qt,da=e.createLinearGradient(-7*Je,-13,6*Je,xe+3);da.addColorStop(0,L($,.05)),da.addColorStop(1,L($,.26)),e.fillStyle=da,e.beginPath(),e.moveTo(1,-13*o.headScale),e.quadraticCurveTo(6.5*Je,1,9.2*Je,xe-.6),e.quadraticCurveTo(3*Je,xe+4.2,0,xe+3.2),e.closePath(),e.fill(),e.fillStyle=L($,.3),e.beginPath(),e.moveTo(-9.2*Je,xe),e.quadraticCurveTo(0,xe+5.8,9.2*Je,xe),e.quadraticCurveTo(0,xe+3,-9.2*Je,xe),e.closePath(),e.fill(),e.fillStyle="rgba(56, 24, 20, 0.62)";for(let A of[-1,1])e.beginPath(),e.ellipse(A*4.5*Je,xe+1.1,2.2*Je,1.1,A*-.28,0,Math.PI*2),e.fill();if(l.noseStud){let A=Ze(l.earringColor,[230,195,92]);e.fillStyle=L(A),e.beginPath(),e.arc(7.4*Je,xe-2.2,1.35,0,Math.PI*2),e.fill(),e.fillStyle="rgba(255, 255, 255, 0.75)",e.beginPath(),e.arc(7*Je,xe-2.6,.5,0,Math.PI*2),e.fill()}e.strokeStyle=L($,.38),e.lineWidth=1.2,e.beginPath(),e.arc(-6.3*Je,xe-.5,3.2*Je,Math.PI*.55,Math.PI*1.45),e.stroke(),e.beginPath(),e.arc(6.3*Je,xe-.5,3.2*Je,-Math.PI*.45,Math.PI*.45),e.stroke(),e.strokeStyle="rgba(255, 246, 240, 0.38)",e.lineWidth=2.1,e.lineCap="round",e.beginPath(),e.moveTo(-.8,-10*o.headScale),e.lineTo(-.9,xe-4.4),e.stroke(),e.fillStyle="rgba(255, 246, 240, 0.35)",e.beginPath(),e.ellipse(-.5,xe-1.4,3.1*Je,2.3,0,0,Math.PI*2),e.fill(),e.fillStyle=L($,.14),e.beginPath(),e.ellipse(0,(xe+29*o.headScale)*.5,2.6,4.6*o.headScale,0,0,Math.PI*2),e.fill();let Xa=30.8*o.headScale+pe*.3,Ht=ce(l.mouthWidth??1,.76,1.3)*o.headScale,Ja=ce(l.lipFullness??1,.65,1.52)*o.headScale,ta=n.phone==="F"||n.phone==="V",aa=n.lipR,an=n.lipS,hi=ce(n.lipC,0,ta?.68:1),je=(20.2+an*8.6-aa*7+K*1.8-Y("frown")*1.2)*Ht,on=17*(Math.max(0,n.jaw-.045)+.09*aa)*(1-hi)**1.25,ma=(ta?Math.max(2.6,on):on<.85?0:on)*o.headScale,Et=Xa-(1.1+zt)*o.headScale*(1-.8*aa),St=Xa-ma*.37,Yt=Xa+ma*.63,xa=((ta?4.1:5.6)+aa*2.4-an*.8)*Ja,Da=(4.4+aa*2.1-an*.7)*Ja;e.fillStyle=L($,.24),e.beginPath(),e.ellipse(0,Yt+xa+3,je*.52,2.3,0,0,Math.PI*2),e.fill();let Qa=(A,y)=>{let I=A+(A-Et)/3,S=y*je*(.48+.32*aa);e.bezierCurveTo(-S,I,S,I,y*je,Et)};if(ma){e.save(),e.beginPath(),e.moveTo(-je,Et),Qa(St,1),Qa(Yt,-1),e.closePath(),e.clip();let A=e.createLinearGradient(0,St-4,0,Yt+6);A.addColorStop(0,"#1c0b12"),A.addColorStop(.55,"#361320"),A.addColorStop(1,"#1d0911"),e.fillStyle=A,e.fillRect(-je-4,St-8,je*2+8,ma+18);let y=Math.max(n.tH*.72,n.tTip*.96),I=Yt+2-y*(ma*.88+3.4*o.headScale),S=je*(n.tTip>.6?.58:.78),H=e.createRadialGradient(0,I+5,2,0,I+8,S);H.addColorStop(0,"#f5879b"),H.addColorStop(1,"#b84962"),e.fillStyle=H,e.beginPath(),e.ellipse(0,I+8,S,9.5*o.headScale,0,Math.PI,Math.PI*2),e.fill();let G=je*.78,j=St+Math.min((3.1-aa*1.9)*o.headScale,ma*(ta?.85:.42));e.fillStyle="#f7f6f1",e.beginPath(),e.roundRect(-G,St-5,G*2,Math.max(1,j-(St-5)),2.2),e.fill(),e.strokeStyle="rgba(155, 148, 138, 0.34)",e.lineWidth=.7;for(let ue of[-G*.48,0,G*.48])e.beginPath(),e.moveTo(ue,St-4),e.lineTo(ue,j),e.stroke();if(ma>5.4*o.headScale&&!ta&&aa<.55){let ue=Yt-2.3*o.headScale+n.jaw*1.3;e.fillStyle="#eae8e1",e.beginPath(),e.roundRect(-G*.88,ue,G*1.76,6*o.headScale,1.8),e.fill()}e.restore()}let ss=Ze(l.lipColor,[214,104,124]);e.fillStyle=L(le(ss,.82)),e.beginPath(),e.moveTo(-je,Et),e.bezierCurveTo(-je*.55,St-Da,-5.2*Ht,St-Da-1.6,0,St-Da+.9),e.bezierCurveTo(5.2*Ht,St-Da-1.6,je*.55,St-Da,je,Et),Qa(St,-1),e.closePath(),e.fill(),e.fillStyle=L(ss),e.beginPath(),e.moveTo(-je,Et),Qa(Yt,1);let rs=Yt+xa+(Yt-Et)/3,is=je*(.62+.21*aa);e.bezierCurveTo(is,rs,-is,rs,-je,Et),e.closePath(),e.fill(),e.strokeStyle="rgba(255, 238, 242, 0.40)",e.lineWidth=1.45,e.beginPath(),e.moveTo(-je*.28,Yt+xa*.34),e.quadraticCurveTo(0,Yt+xa*.61,je*.28,Yt+xa*.34),e.stroke();for(let A of[-1,1])e.fillStyle="rgba(68, 20, 32, 0.42)",e.beginPath(),e.arc(A*je,Et,.94*o.headScale,0,Math.PI*2),e.fill();let ls=ce(l.dimples??0,0,1);if(ls>.02){e.strokeStyle=L($,(.18+ls*.34)*ce(.65+zt*.1,.6,1.25)),e.lineWidth=1.3,e.lineCap="round";for(let A of[-1,1]){let y=A*(je+5.4*o.headScale);e.beginPath(),e.moveTo(y-A*.6,Et-4.4*o.headScale),e.quadraticCurveTo(y+A*2.8,Et,y-A*.4,Et+4.8*o.headScale),e.stroke()}}if(ma||(e.strokeStyle="rgba(68, 20, 32, 0.66)",e.lineWidth=1.35,e.beginPath(),e.moveTo(-je,Et),Qa(Xa,1),e.stroke()),kt==="mustache"||kt==="beard"||kt==="goatee"){e.fillStyle=L(le(Vt,.97)),e.beginPath();let A=St-Da-2.2;e.moveTo(0,A-2.6),e.quadraticCurveTo(je*.65,A-3.6,je+2,Et-1.5),e.quadraticCurveTo(je*.55,A+2.2,0,A+.8),e.quadraticCurveTo(-je*.55,A+2.2,-je-2,Et-1.5),e.quadraticCurveTo(-je*.65,A-3.6,0,A-2.6),e.closePath(),e.fill()}let bt=l.glasses||"none";if(bt!=="none"){let A=Ze(l.glassesColor,[31,36,48]),y=-11.5*o.headScale,I=16.5*Fe,S=11.8*Fe;if(bt==="visor"){let H=e.createLinearGradient(-M-I,y-S,M+I,y+S);H.addColorStop(0,L(A,.58)),H.addColorStop(.5,"rgba(255, 255, 255, 0.35)"),H.addColorStop(1,L(A,.62)),e.fillStyle=H,e.strokeStyle=L(A,.95),e.lineWidth=1.8,e.beginPath(),e.roundRect(-M-I,y-S*.85,(M+I)*2,S*1.75,8),e.fill(),e.stroke()}else{let H=bt==="shades";e.strokeStyle=L(A),e.lineWidth=bt==="bold"?3:bt==="cat_eye"?2.6:bt==="round"||bt==="aviator"?1.5:2.2;for(let G of[-1,1]){let j=G*M;e.fillStyle=H?L(A,.72):bt==="aviator"?"rgba(120, 150, 170, 0.34)":"rgba(220, 238, 255, 0.11)",e.beginPath(),bt==="round"?e.arc(j,y,I*.86,0,Math.PI*2):bt==="cat_eye"?(e.moveTo(j-G*I*.9,y-S*.5),e.quadraticCurveTo(j,y-S*.86,j+G*I*1.12,y-S*1.02),e.quadraticCurveTo(j+G*I*1.02,y+S*.5,j+G*I*.3,y+S*.78),e.quadraticCurveTo(j-G*I*.86,y+S*.8,j-G*I*.9,y-S*.5),e.closePath()):bt==="aviator"?(e.moveTo(j-G*I*.88,y-S*.62),e.quadraticCurveTo(j,y-S*.9,j+G*I*.98,y-S*.6),e.quadraticCurveTo(j+G*I*1.04,y+S*.6,j+G*I*.2,y+S*1),e.quadraticCurveTo(j-G*I*.84,y+S*.86,j-G*I*.88,y-S*.62),e.closePath()):e.roundRect(j-I*.92,y-S*.82,I*1.84,S*1.64,bt==="bold"?4.5:6),e.fill(),e.stroke()}e.beginPath(),e.moveTo(-M+I*(bt==="round"?.84:.9),y-1.5),e.quadraticCurveTo(0,y-4.2,M-I*(bt==="round"?.84:.9),y-1.5),e.stroke()}}e.restore();let lt=l.hairStyle||"side_sweep";if(lt!=="none"){let A=["long_waves","sleek_bob","shoulder_lob","long_straight","braids"].includes(lt),y=lt==="quiff"||lt==="side_sweep"||lt==="pixie",I=lt==="quiff"?-1.38:lt==="pixie"?-1.18:-1.24,S=e.createLinearGradient(-26,-o.headH-24,26,-10);if(S.addColorStop(0,L(_e(ee,me,.32))),S.addColorStop(.53,L(ee)),S.addColorStop(1,L(le(ee,.66))),e.fillStyle=S,e.save(),Ee(),e.beginPath(),A){let H=lt==="sleek_bob"?36*o.headScale:lt==="long_straight"?31*o.headScale:24*o.headScale;e.moveTo(-o.headW-7,-8),e.bezierCurveTo(-o.headW-13,-o.headH-25,o.headW+13,-o.headH-25,o.headW+7,-8),e.quadraticCurveTo(o.headW+4,14,o.headW-.5,H),e.bezierCurveTo(o.headW-1,-o.headH*.67,o.headW*.38,-o.headH*.48,-o.headW*.14,-o.headH*.84),e.bezierCurveTo(-o.headW*.28,-o.headH*.58,-o.headW*.91,-o.headH*.6,-o.headW+.5,H),e.quadraticCurveTo(-o.headW-4,14,-o.headW-7,-8)}else if(y)e.save(),e.scale(o.headW,o.headH),e.moveTo(-1.02,.08),e.bezierCurveTo(-1.18,-.62,-.85,I,-.23,I),e.bezierCurveTo(.46,I-.04,1.18,-.88,1.04,-.08),e.lineTo(.96,.12),e.quadraticCurveTo(.94,-.13,.76,-.37),e.quadraticCurveTo(.82,-.23,.79,-.18),e.bezierCurveTo(.62,-.46,.11,-.67,-.24,-.72),e.quadraticCurveTo(-.43,-.7,-.68,-.54),e.quadraticCurveTo(-.87,-.41,-.94,.06),e.restore();else if(lt==="curly_halo"||lt==="afro"){let H=lt==="afro"?1.7:1;e.moveTo(-o.headW-11*H,-6),e.bezierCurveTo(-o.headW-22*H,-o.headH-28*H,o.headW+22*H,-o.headH-28*H,o.headW+11*H,-6),e.quadraticCurveTo(o.headW-4,-36*o.headScale,18,-44*o.headScale),e.quadraticCurveTo(0,-39*o.headScale,-18,-44*o.headScale),e.quadraticCurveTo(-o.headW+4,-36*o.headScale,-o.headW-11*H,-6)}else if(lt==="buzz")e.fillStyle=L(ee,.72),e.moveTo(-o.headW-1.5,-12),e.bezierCurveTo(-o.headW-4,-o.headH-8,o.headW+4,-o.headH-8,o.headW+1.5,-12),e.quadraticCurveTo(o.headW-5,-42*o.headScale,0,-46*o.headScale),e.quadraticCurveTo(-o.headW+5,-42*o.headScale,-o.headW-1.5,-12);else if(lt==="mohawk"){e.fillStyle=L(ee,.55),e.moveTo(-o.headW-1.5,-12),e.bezierCurveTo(-o.headW-4,-o.headH-8,o.headW+4,-o.headH-8,o.headW+1.5,-12),e.quadraticCurveTo(o.headW-5,-42*o.headScale,0,-46*o.headScale),e.quadraticCurveTo(-o.headW+5,-42*o.headScale,-o.headW-1.5,-12),e.closePath(),e.fill(),e.fillStyle=S;let H=o.headW*.3,G=-o.headH-31;e.beginPath(),e.moveTo(-H,-43*o.headScale),e.bezierCurveTo(-H-5,-o.headH-6,-H-1,G+8,-H*.45,G),e.quadraticCurveTo(1,G-6,H*.6,G+3),e.bezierCurveTo(H+4,G+10,H+5,-o.headH-6,H,-43*o.headScale),e.quadraticCurveTo(0,-49*o.headScale,-H,-43*o.headScale)}else e.moveTo(-o.headW-5,-10),e.bezierCurveTo(-o.headW-10,-o.headH-15,-20,-o.headH-22,6,-o.headH-19),e.bezierCurveTo(32,-o.headH-16,o.headW+10,-o.headH-10,o.headW+5,-10),e.lineTo(o.headW,5),e.lineTo(o.headW-4,5),e.quadraticCurveTo(o.headW-4.5,-24,o.headW-10,-38*o.headScale),e.bezierCurveTo(o.headW*.6,-o.headH*.67,o.headW*.46,-o.headH*.67,o.headW*.31,-o.headH*.82),e.quadraticCurveTo(o.headW*.05,-o.headH*.6,-o.headW*.55,-o.headH*.65),e.bezierCurveTo(-36,-45*o.headScale,-o.headW+6,-30,-o.headW+4,5),e.lineTo(-o.headW,5);if(e.closePath(),e.fill(),lt!=="buzz"&&lt!=="mohawk"){if(e.save(),e.clip(),e.scale(o.headW,o.headH),e.fillStyle=L(_e(ee,me,.4),.72),fe){e.fillStyle=L(_e(ee,me,.29),.6);for(let[H,G,j]of[[-.84,-.6,-.8],[-.65,-.91,-.45],[-.36,-1.02,-.29],[.16,-1.02,.22],[.46,-.88,.52],[.76,-.75,.8]])e.save(),e.translate(H,G),e.rotate(j),e.beginPath(),e.moveTo(-.15,.04),e.bezierCurveTo(-.12,-.06,.04,-.13,.15,-.025),e.bezierCurveTo(.06,-.06,-.005,-.055,-.15,.04),e.fill(),e.restore()}else if(y)for(let[H,G]of[[-.92,-.24],[-.69,-.54],[.36,-.52],[.76,-.36],[.99,-.12]]){let j=-.38+H*.08;e.beginPath(),e.moveTo(j,I+.09),e.bezierCurveTo(j+H*.26,I+.37,H*.8,G-.24,H,G),e.bezierCurveTo(H*.72,G-.28,j+H*.16,I+.48,j,I+.09),e.fill()}else{let H=A?-.14:.31,G=A?-1.09:-1.25;for(let j of[-1,1])e.beginPath(),e.moveTo(H,G+.06),e.bezierCurveTo(H+j*.36,G-.06,j*1.01,-.86,j*1.02,-.19),e.bezierCurveTo(j*.91,-.85,H+j*.35,G+.09,H,G+.06),e.fill(),e.beginPath(),e.moveTo(H,G+.13),e.bezierCurveTo(H+j*.19,G+.26,j*.83,-.83,j*.96,-.43),e.bezierCurveTo(j*.72,-.76,H+j*.16,G+.31,H,G+.13),e.fill()}e.restore()}if(l.fringe&&lt!=="buzz"&&lt!=="mohawk"){let H=-o.headH*.82,G=-35*o.headScale,j=o.headW-3;e.beginPath(),e.moveTo(-j-2,H+10),e.quadraticCurveTo(0,H-6,j+2,H+10),e.lineTo(j,G+1);for(let ue=5;ue>=-5;ue--)e.lineTo(ue/5*j,G+(ue%2?2.2:0)+Math.abs(ue)*.35);e.closePath(),e.fill()}e.restore()}if(ne!=="none"){let A=Ze(l.headwearColor,[180,69,47]),y=-o.headH*.56,I=o.headW+(ne==="headband"?5.5:7.5);if(ne==="headband")e.strokeStyle=L(A),e.lineWidth=6.5*o.headScale,e.lineCap="round",e.beginPath(),e.moveTo(-I+1,y+8),e.quadraticCurveTo(0,y-15,I-1,y+8),e.stroke(),e.strokeStyle="rgba(255, 255, 255, 0.22)",e.lineWidth=1.4,e.beginPath(),e.moveTo(-I+5,y+4),e.quadraticCurveTo(0,y-17.5,I-5,y+4),e.stroke();else if(ne==="beret"){let S=e.createLinearGradient(-I,-o.headH-26,I,y+8);S.addColorStop(0,L(le(A,1.18))),S.addColorStop(1,L(le(A,.72))),e.fillStyle=S,e.beginPath(),e.moveTo(-I+1,y+6),e.bezierCurveTo(-I-20,y-12,-o.headW*.9,-o.headH-30,-4,-o.headH-24),e.bezierCurveTo(o.headW*.9,-o.headH-19,I+9,y-12,I-1,y+6),e.quadraticCurveTo(0,y-6,-I+1,y+6),e.closePath(),e.fill(),e.fillStyle=L(le(A,.66)),e.beginPath(),e.moveTo(-I+1,y+6),e.quadraticCurveTo(0,y-6,I-1,y+6),e.quadraticCurveTo(0,y-1.5,-I+1,y+6),e.fill(),e.strokeStyle=L(le(A,.7)),e.lineWidth=2.2,e.lineCap="round",e.beginPath(),e.moveTo(-7,-o.headH-25),e.lineTo(-9.5,-o.headH-30.5),e.stroke()}else if(ne==="headphones"){e.strokeStyle=L(le(A,.9)),e.lineWidth=5.2*o.headScale,e.lineCap="round",e.beginPath(),e.moveTo(-o.headW-5,-8),e.bezierCurveTo(-o.headW-9,-o.headH-22,o.headW+9,-o.headH-22,o.headW+5,-8),e.stroke();for(let S of[-1,1]){let H=S*(o.headW+3.5)-te*.42,G=e.createLinearGradient(H-7,-18,H+7,14);G.addColorStop(0,L(le(A,1.2))),G.addColorStop(1,L(le(A,.68))),e.fillStyle=G,e.beginPath(),e.roundRect(H-7.5,-18,15,33,7),e.fill(),e.fillStyle="rgba(15, 23, 42, 0.5)",e.beginPath(),e.roundRect(H-S*6.5-2,-14,4,25,2),e.fill()}}else if(ne==="bow"){e.save(),e.translate(o.headW*.5,-o.headH-7),e.rotate(.3);for(let S of[-1,1]){let H=e.createLinearGradient(0,-10,S*18,10);H.addColorStop(0,L(le(A,.8))),H.addColorStop(1,L(le(A,1.16))),e.fillStyle=H,e.beginPath(),e.moveTo(0,0),e.bezierCurveTo(S*6,-13,S*20,-12,S*18,0),e.bezierCurveTo(S*20,12,S*6,13,0,0),e.fill()}e.fillStyle=L(le(A,.68)),e.beginPath(),e.roundRect(-3.8,-4.8,7.6,9.6,2.6),e.fill(),e.restore()}else if(ne==="flower"){let S=-o.headW*.86,H=-o.headH*.5;e.fillStyle=L(A),e.strokeStyle=L(le(A,.7),.7),e.lineWidth=.7;for(let G=0;G<5;G++){let j=G/5*Math.PI*2-Math.PI/2;e.beginPath(),e.ellipse(S+Math.cos(j)*6.4,H+Math.sin(j)*6.4,5.4,3.7,j,0,Math.PI*2),e.fill(),e.stroke()}e.fillStyle="#f2c94c",e.beginPath(),e.arc(S,H,3.2,0,Math.PI*2),e.fill()}else if(ne==="tiara"){let S=-o.headH*.93,H=o.headW*.64;e.fillStyle=L(A),e.strokeStyle=L(le(A,.66),.85),e.lineWidth=.8,e.beginPath(),e.moveTo(-H,S+5),e.quadraticCurveTo(0,S-4,H,S+5),e.lineTo(H-1,S+9),e.quadraticCurveTo(0,S,-H+1,S+9),e.closePath(),e.fill(),e.stroke();for(let[G,j]of[[-H*.5,7.5],[0,12.5],[H*.5,7.5]]){let ue=G===0?S+.5:S+1.6;e.beginPath(),e.moveTo(G-4.6,ue+1.6),e.lineTo(G,ue-j),e.lineTo(G+4.6,ue+1.6),e.closePath(),e.fill(),e.stroke()}e.fillStyle=L(O),e.beginPath(),e.arc(0,S-5.4,2.5,0,Math.PI*2),e.fill(),e.fillStyle="rgba(255, 255, 255, 0.75)",e.beginPath(),e.arc(-.8,S-6.2,.8,0,Math.PI*2),e.fill()}else if(ne==="fedora"){let S=y+5,H=o.headW+25,G=-o.headH-31,j=e.createLinearGradient(-I,G,I,S);j.addColorStop(0,L(le(A,1.18))),j.addColorStop(1,L(le(A,.74))),e.fillStyle=j,e.beginPath(),e.moveTo(-I+2,S),e.bezierCurveTo(-I-2,G+14,-o.headW*.62,G,-8,G+3),e.quadraticCurveTo(0,G+9,8,G+3),e.bezierCurveTo(o.headW*.62,G,I+2,G+14,I-2,S),e.closePath(),e.fill(),e.fillStyle=L(le(A,.48)),e.beginPath(),e.moveTo(-I+1,S-10),e.quadraticCurveTo(0,S-18,I-1,S-10),e.lineTo(I-2,S),e.quadraticCurveTo(0,S-9,-I+2,S),e.closePath(),e.fill();let ue=e.createLinearGradient(0,S-10,0,S+6);ue.addColorStop(0,L(le(A,1.06))),ue.addColorStop(1,L(le(A,.6))),e.fillStyle=ue,e.beginPath(),e.moveTo(-H,S+4),e.quadraticCurveTo(0,S-15,H,S+4),e.quadraticCurveTo(0,S-2,-H,S+4),e.closePath(),e.fill()}else if(ne==="chef"){let S=y-17,H=-o.headH-46,G=e.createLinearGradient(-I,H,I,y+6);G.addColorStop(0,L(le(A,1.08))),G.addColorStop(1,L(le(A,.84))),e.fillStyle=G,e.beginPath(),e.moveTo(-I+2,S+2),e.bezierCurveTo(-I-22,S-6,-I-14,H+6,-o.headW*.42,H+6),e.bezierCurveTo(-o.headW*.3,H-8,o.headW*.3,H-8,o.headW*.42,H+6),e.bezierCurveTo(I+14,H+6,I+22,S-6,I-2,S+2),e.closePath(),e.fill(),e.strokeStyle=L(le(A,.66),.55),e.lineWidth=1;for(let j of[-.5,0,.5])e.beginPath(),e.moveTo(j*I,S-5+Math.abs(j)*4),e.quadraticCurveTo(j*I*1.25,H+26,j*I*1.05,H+14),e.stroke();e.fillStyle=L(le(A,.93)),e.beginPath(),e.moveTo(-I+1,y+6),e.lineTo(-I+2,S),e.quadraticCurveTo(0,S-9,I-2,S),e.lineTo(I-1,y+6),e.quadraticCurveTo(0,y-5,-I+1,y+6),e.closePath(),e.fill(),e.stroke()}else if(ne==="headscarf"){let S=-o.headH*.64,H=-o.headH*1.36-10,G=Me+1,j=o.cheekW*.93,ue=e.createLinearGradient(-I,-o.headH-12,I,G+16);ue.addColorStop(0,L(le(A,1.16))),ue.addColorStop(.6,L(A)),ue.addColorStop(1,L(le(A,.74))),e.fillStyle=ue,e.beginPath(),e.moveTo(-o.headW-8,4),e.bezierCurveTo(-o.headW-13,H,o.headW+13,H,o.headW+8,4),e.bezierCurveTo(o.headW+9,34,o.jawW+12,G+6,o.neckHalfW+15,G+20),e.lineTo(-o.neckHalfW-15,G+20),e.bezierCurveTo(-o.jawW-12,G+6,-o.headW-9,34,-o.headW-8,4),e.closePath(),e.moveTo(0,S),e.bezierCurveTo(-j*1.02,S,-j*1.04,G-14,0,G),e.bezierCurveTo(j*1.04,G-14,j*1.02,S,0,S),e.closePath(),e.fill("evenodd"),e.strokeStyle=L(le(A,.66),.6),e.lineWidth=1.1,e.beginPath(),e.moveTo(-o.headW*.5,-o.headH*.93),e.quadraticCurveTo(-o.headW-1,-o.headH*.5,-o.headW-2,14),e.moveTo(o.headW*.5,-o.headH*.93),e.quadraticCurveTo(o.headW+1,-o.headH*.5,o.headW+2,14),e.stroke()}else{let S=ne==="cap",H=-o.headH-(S?17:23),G=e.createLinearGradient(-I,H,I,y+10);if(G.addColorStop(0,L(le(A,1.2))),G.addColorStop(.6,L(A)),G.addColorStop(1,L(le(A,.7))),e.fillStyle=G,e.beginPath(),e.moveTo(-I,y+6),e.bezierCurveTo(-I-5,H+6,-o.headW*.5,H,0,H),e.bezierCurveTo(o.headW*.5,H,I+5,H+6,I,y+6),e.quadraticCurveTo(0,y-5,-I,y+6),e.closePath(),e.fill(),S){e.strokeStyle=L(le(A,.7),.55),e.lineWidth=1.1;for(let ue of[-.52,0,.52])e.beginPath(),e.moveTo(0,H+1),e.quadraticCurveTo(ue*I*1.25,H+12,ue*I,y+2-(1-ue*ue)*6),e.stroke();e.fillStyle=L(le(A,.78)),e.beginPath(),e.arc(0,H+1.2,2.8,0,Math.PI*2),e.fill();let j=e.createLinearGradient(0,y-4,0,y+17);j.addColorStop(0,L(le(A,.74))),j.addColorStop(1,L(le(A,.5))),e.fillStyle=j,e.beginPath(),e.moveTo(-I+.5,y+6),e.quadraticCurveTo(0,y-5,I-.5,y+6),e.bezierCurveTo(I+4,y+15,o.headW*.6,y+18,0,y+15),e.bezierCurveTo(-o.headW*.6,y+18,-I-4,y+15,-I+.5,y+6),e.closePath(),e.fill()}else{let j=12*o.headScale;e.fillStyle=L(le(A,.84)),e.beginPath(),e.moveTo(-I-1.5,y+7),e.quadraticCurveTo(0,y-5,I+1.5,y+7),e.lineTo(I+1.5,y+7-j),e.quadraticCurveTo(0,y-5-j,-I-1.5,y+7-j),e.closePath(),e.fill(),e.strokeStyle=L(le(A,.62),.7),e.lineWidth=1.1;for(let ue=-6;ue<=6;ue++){let Ce=ue/6.5*I,Qe=(1-(Ce/I)**2)*12;e.beginPath(),e.moveTo(Ce,y+7-Qe-.5),e.lineTo(Ce,y+7-Qe-j+.5),e.stroke()}}}}if(l.headsetMic){let A=o.headW-.5-te*.42,y=16*o.headScale+10*Ht+te*.65,I=36*o.headScale+pe*.3;e.strokeStyle="#1e293b",e.lineWidth=2.2,e.lineCap="round",e.beginPath(),e.moveTo(A+2,-2),e.quadraticCurveTo(A-2,29*o.headScale+pe*.25,y,I),e.stroke(),e.fillStyle="#0f172a",e.beginPath(),e.ellipse(A+2.5,-2,4.2,8.5,0,0,Math.PI*2),e.fill(),e.fillStyle="#1e293b",e.beginPath(),e.ellipse(y,I,4.2,2.8,-.15,0,Math.PI*2),e.fill(),n.energy>.06&&(e.fillStyle=L(O,Math.min(.95,.35+n.energy*.8)),e.beginPath(),e.arc(y-1.5,I,1.5,0,Math.PI*2),e.fill())}if(i.showVoiceWaves&&n.energy>.08)for(let A=0;A<2;A++){let y=(n.wavePhase+A*.5)%1,I=30*o.headScale+y*24,S=(1-y)*Math.min(.42,n.energy*.48);e.strokeStyle=L(O,S),e.lineWidth=1.5,e.beginPath(),e.arc(te*.65,31*o.headScale+pe*.3,I,-.42,.42),e.stroke(),e.beginPath(),e.arc(te*.65,31*o.headScale+pe*.3,I,Math.PI-.42,Math.PI+.42),e.stroke()}if(e.restore(),e.restore(),i.showSculptHandles){let A=bi(t,a,l),y=i.activeSculptId||"",I=i.hoverSculptId||"",S=Math.max(1,Math.min(t,a)/340);e.save();for(let H of A){let G=H.id===y||H.id===I,j=(G?9.5:7)*S;if(H.mirrorX!==void 0&&(e.save(),e.setLineDash([3*S,4*S]),e.strokeStyle=G?"rgba(56, 189, 248, 0.55)":"rgba(255, 255, 255, 0.16)",e.lineWidth=1.1*S,e.beginPath(),e.moveTo(H.mirrorX,H.y),e.lineTo(H.x,H.y),e.stroke(),e.restore(),e.beginPath(),e.arc(H.mirrorX,H.y,j*.85,0,Math.PI*2),e.fillStyle=G?"#38bdf8":"rgba(15, 23, 42, 0.72)",e.fill(),e.strokeStyle="#ffffff",e.lineWidth=1.7*S,e.stroke()),e.beginPath(),e.arc(H.x,H.y,j+4.5*S,0,Math.PI*2),e.fillStyle=G?"rgba(56, 189, 248, 0.28)":"rgba(56, 189, 248, 0.14)",e.fill(),e.beginPath(),e.arc(H.x,H.y,j,0,Math.PI*2),e.fillStyle=G?"#38bdf8":"#0ea5e9",e.fill(),e.strokeStyle="#ffffff",e.lineWidth=2*S,e.stroke(),G){e.font=`600 ${Math.round(11.5*S)}px system-ui, -apple-system, sans-serif`;let ue=e.measureText(H.label).width+16*S,Ce=22*S,Qe=ce(H.x-ue*.5,6*S,t-ue-6*S),at=H.y>44*S?H.y-32*S:H.y+16*S;e.fillStyle="rgba(15, 23, 42, 0.92)",e.beginPath(),e.roundRect(Qe,at,ue,Ce,6*S),e.fill(),e.strokeStyle="rgba(56, 189, 248, 0.65)",e.lineWidth=1*S,e.stroke(),e.fillStyle="#f8fafc",e.fillText(H.label,Qe+8*S,at+Ce*.68)}}e.restore()}}var Mo=2*Math.PI,En=([e,t,a])=>{let s=Math.hypot(e,t,a)||1;return[e/s,t/s,a/s]},On=([e,t,a],[s,n,r])=>[t*r-a*n,a*s-e*r,e*n-t*s],yn=(e,t)=>e.map((a,s)=>a-t[s]),Ut=e=>Number.parseInt(e.slice(1),16);function $t(e,t,a){let s=e>>16,n=e>>8&255,r=e&255;return Math.round(s+((t>>16)-s)*a)<<16|Math.round(n+((t>>8&255)-n)*a)<<8|Math.round(r+((t&255)-r)*a)}function B(e,t,a){return"#"+$t(Ut(e),Ut(t),a).toString(16).padStart(6,"0")}function An(e,t,a=!1){let s=[];for(let n=0;n<e-1;n++)for(let r=0;r<t;r++){let i=n*t+r,l=n*t+(r+1)%t,u=i+t,h=l+t;s.push(...a?[[i,u,l],[l,u,h]]:[[i,l,u],[l,h,u]])}return s}function vs(e,t,a,s){let n=e.length,r=n+a;e.push(...e.slice(0,a),...e.slice(-a));for(let i=1;i<a-1;i++)s?t.push([n,n+i,n+i+1],[r,r+i+1,r+i]):t.push([n,n+i+1,n+i],[r,r+i,r+i+1])}var Ga=class{constructor(){Pa(this,"data",[]);Pa(this,"indices",[]);Pa(this,"parts",[]);Pa(this,"finish",0);Pa(this,"scale",1)}markPart(t){this.parts.push({start:this.data.length/10,name:t})}mesh(t,a,s,n=t,r=null){let i=t.map(()=>[0,0,0]);for(let[h,c,o]of a){let d=On(yn(n[c],n[h]),yn(n[o],n[h]));for(let p of[h,c,o])for(let m=0;m<3;m++)i[p][m]+=d[m]}let l=typeof s=="string"?Ut(s):null,u=this.data.length/10;for(let h=0;h<t.length;h++){let[c,o,d]=t[h],p=l??s[h],m=(p>>16)/255,f=(p>>8&255)/255,g=(p&255)/255,E=r?r[h]:0;this.data.push(c*this.scale,o*this.scale,d*this.scale,...En(i[h]),m*(1-.62*E),f*(1-E),g*(1-.86*E),this.finish)}for(let[h,c,o]of a)this.indices.push(u+h,u+c,u+o)}ellipsoid(t,a,s,{rotation:n=[0,0,0],sides:r=20,rings:i=12}={}){let l=[],[u,h,c]=t,[o,d,p]=a,[m,f,g]=n.map(Math.sin),[E,T,R]=n.map(Math.cos);for(let W=0;W<=i;W++){let C=Math.PI*(W/i-.5);for(let U=0;U<r;U++){let $=Mo*U/r,ee=o*Math.cos(C)*Math.sin($),me=d*Math.sin(C),P=p*Math.cos(C)*Math.cos($),k=me*E-P*m,O=me*m+P*E,b=ee*T+O*f;l.push([u+b*R-k*g,h+b*g+k*R,c+O*T-ee*f])}}this.mesh(l,An(i+1,r),s)}loft(t,a,{sides:s=28,pleat:n=0}={}){let r=[];for(let[u,h,c,o=0,d=0]of t)for(let p=0;p<s;p++){let m=p*Mo/s,f=1+n*Math.cos(12*m);r.push([d+h*Math.sin(m)*f,u,o+c*Math.cos(m)*f])}let i=t[1][0]<t[0][0],l=An(t.length,s,i);vs(r,l,s,i),this.mesh(r,l,a)}tube(t,a,s,{sides:n=10}={}){let r=[];for(let l=0;l<t.length;l++){let u=En(yn(t[Math.min(t.length-1,l+1)],t[Math.max(0,l-1)])),h=En(On(u,Math.abs(u[2])<.94?[0,0,1]:[0,1,0])),c=On(h,u),o=Array.isArray(a)?a[l]:a,[d,p]=Array.isArray(o)?o:[o,o];for(let m=0;m<n;m++){let f=Math.cos(Mo*m/n)*d,g=Math.sin(Mo*m/n)*p;r.push(t[l].map((E,T)=>E+f*h[T]+g*c[T]))}}let i=An(t.length,n,!0);vs(r,i,n,!0),this.mesh(r,i,s)}};var Nt=Math.PI,it=(e,t,a)=>e+(t-e)*a,Us=e=>Math.max(0,Math.min(1,e)),Ys=e=>(e=Us(e),e*e*(3-2*e));function mt(e,t,a,s,n,r){let i=[],l=[];for(let u=0;u<=s;u++)for(let h=0;h<=a;h++)if(i.push(n(h/a,u/s)),u&&h){let c=u*(a+1)+h,o=c-a-1,d=o-1,p=c-1;t>0?l.push([d,p,o],[o,p,c]):l.push([d,o,p],[o,c,p])}e.mesh(i,l,r)}var Ma=(e,t)=>Array.from({length:e+1},(a,s)=>t(s/e));function Cs(e,t,a,s,n,r,i,l,u){let h=t==="court_high_tops",c=t==="slingback_pumps",o=t==="brogue_oxfords";if(!h&&!c&&!o)return!1;let{shoeColor:d,shoeTrim:p,shoeSole:m}=a,f=B(d,"#2e2331",.36),g=B(m,p,.42),E=h?.188:c?.164:.18,T=h?.7:c?.73:.65,R=h?-.187:-.167,W=R+T,C=c?.245:o?.063:0,U=h?.091:c?.028:.047,$=(v,N,K)=>[n*(r+v+.08*K),i+l*N,K],ee=v=>C*(1-Ys((v-.16)/.48)),me=v=>it(R,W,v),P=v=>{let N=Math.max(.007,Math.sin(Nt*Us(v)))**(c?.66:.42),K=1-.12*Math.exp(-(((v-.43)/.14)**2))+.15*Math.exp(-(((v-.72)/.17)**2));return E*N*K*(c?1-.64*Ys((v-.63)/.37):1)},k=(v,N,K,x=0)=>$(v*(P(N)+x),ee(N)+K,me(N)),O=v=>(.068+.094*(1-v)+.105*Math.exp(-(((v-.41)/.22)**2)))*(.25+.75*Math.max(0,Math.sin(Nt*v))**.24),b=(v,N,K=0)=>$((1+K)*v*P(N),ee(N)+U+.029+O(N)*Math.sqrt(Math.max(0,1-v*v))+.54*K,me(N)),w=(v,N,K=0)=>{let x=2*Nt*v;return k(Math.sign(Math.sin(x)),(1+Math.cos(x))/2,N,K)};mt(e,n,64,2,(v,N)=>w(v,it(.009,U,N),.004*Math.sin(Nt*N)),m),mt(e,-n,12,36,(v,N)=>k(2*v-1,N,.009),m),e.tube(Ma(72,v=>w(v,U-.006,.003)),h?.009:.006,g,{sides:7});let Y=R+.065;if(C){let v=c?.029:.107,N=c?.034:.085,K=(x,q)=>$((v+q*(c?.038:.009))*Math.sin(x),it(.009,C+U,q),Y+q*(c?.026:0)+(N+.014*q)*Math.cos(x));mt(e,n,30,5,(x,q)=>K(2*Nt*x,q),m),mt(e,-n,28,1,(x,q)=>$(v*q*Math.sin(2*Nt*x),.009,Y+N*q*Math.cos(2*Nt*x)),m),o&&e.tube(Ma(32,x=>K(2*Nt*x,.45)),.006,g,{sides:6})}mt(e,n,64,2,(v,N)=>w(v,U+.03*N),c?p:d),c&&!s?mt(e,n,20,32,(v,N)=>k((2*v-1)*.99,N,U+.031),B(d,p,.35)):mt(e,n,28,42,(v,N)=>b(2*v-1,N),c?s:d);let z=(v,N,K,x,q,te)=>e.tube(Ma(14,ne=>b(it(K,x,ne),it(v,N,ne),.014+.006*Math.sin(Nt*ne))),te,q,{sides:7}),ae=(v,N,K,x)=>e.ellipsoid(b(v,N,.014),[K,.55*K,K],x,{sides:9,rings:5});if(c){let v=x=>.605-.34*Math.abs(x)**2;mt(e,n,30,25,(x,q)=>{let te=2*x-1;return b(te,it(v(te),1,q),.012)},d),e.tube(Ma(38,x=>{let q=2*x-1;return b(q,v(q),.015)}),.009,p,{sides:7});let N=(x,q=0)=>$(.137*Math.sin(x),C+.145+.037*Math.cos(x)+q,.01-.159*Math.cos(x));mt(e,n,40,2,(x,q)=>N(it(-2.16,2.16,x),.027*q),d);let K=N(1.59,.014);e.ellipsoid(K,[.014,.028,.029],p,{sides:10,rings:8});for(let x of[-1,1])mt(e,n,8,14,(q,te)=>{let ne=Math.sin(Nt*te)**.65;return b(x*(.045+.65*te),.69+.038*te+(q-.5)*.145*ne,.044+.044*ne)},p);return e.ellipsoid(b(0,.695,.064),[.032,.027,.023],p,{sides:14,rings:7}),!0}if(h){let N=(x,q,te=0)=>{let ne=2*Nt*x,ye=(1+Math.cos(ne))*.5,we=it(.175,.58-.06*ye,q),Ee=u(3.58-we),Te=it(.157,Ee.rx+.033,q),pe=it(.185,Ee.rz+.033,q);return $(Ee.x-r+(Te+te)*Math.sin(ne),we,Ee.z+.018*(1-q)+(pe+te)*Math.cos(ne))};mt(e,n,48,12,(x,q)=>N(x,q),d),mt(e,n,48,4,(x,q)=>N(x,it(.73,.96,q),.006),B(d,p,.3)),e.tube(Ma(54,x=>N(x,1,.005)),.019,p,{sides:9}),mt(e,n,25,15,(x,q)=>b(2*x-1,it(.77-.043*(2*x-1)**2,1,q),.012),p);for(let x of[-1,1])mt(e,n,22,3,(q,te)=>{let ne=it(.21,.73,q),ye=it(.9,.65+.15*Math.cos(q*Nt),te);return b(x*ye,ne,.02)},B(p,d,.26));let K=(x,q)=>$(x*.065,.22+.315*q,.238-.105*q);mt(e,n,9,13,(x,q)=>K(2*x-1,q),f);for(let x=0;x<4;x++){let q=.06+.22*x;for(let te of[-1,1])e.tube(Ma(9,ne=>{let ye=K(te*it(-1,1,ne),q+.17*ne);return ye[2]+=.012+.013*Math.sin(Nt*ne),ye}),.01,p,{sides:7})}}else{let v=N=>.62+.12*Math.exp(-((N/.28)**2))-.19*Math.abs(N)**2;mt(e,n,30,22,(N,K)=>{let x=2*N-1;return b(x,it(v(x),1,K),.012)},B(d,p,.24)),e.tube(Ma(30,N=>{let K=2*N-1;return b(K,v(K),.023)}),.005,f,{sides:6});for(let N=0;N<17;N++){let K=it(-.92,.92,N/16);ae(K,v(K)+.027,.0085,f)}for(let N of[-1,1]){mt(e,n,6,18,(K,x)=>b(N*it(.25,.9,K),it(.16,.57-.07*K,x),.013),d);for(let K of[.33,.4,.47])ae(N*.31,K,.014,f),z(K,K+.033,N*.29,-N*.29,p,.008)}for(let[N,K]of[[0,.85],[-.18,.82],[.18,.82],[-.34,.8],[.34,.8]])ae(N,K,.009,f)}return!0}var Ni=Math.PI*2,Mt=(e,t,a)=>e+(t-e)*a;function nt(e,t,a,{flip:s=!1,capTop:n=!1,capBottom:r=!1,pleats:i=0}={}){let l=t[0].length,u=[],h=[];for(let d=1;d<t.length;d++)for(let p=0;p<l;p++){let m=(d-1)*l+p,f=(d-1)*l+(p+1)%l,g=m+l,E=f+l,T=p*i/l%1;(i&&T>=.26&&T<.43?h:u).push([m,g,f],[f,g,E])}let c=(d,p,m,f)=>{if(f)for(let g of p)[g[1],g[2]]=[g[2],g[1]];e.mesh(d,p,m)},o=t.flat();c(o,u,a,s),h.length&&c(o,h,B(a,"#55344b",.19),s);for(let[d,p,m]of[[n,t[0],s],[r,t.at(-1),!s]]){if(!d)continue;let f=[0,1,2].map(E=>p.reduce((T,R)=>T+R[E],0)/l),g=[];for(let E=0;E<l;E++)g.push([l,E,(E+1)%l]);c([...p,f],g,B(a,"#3c2f40",.12),m)}}function ga(e,t){return Array.from({length:e},(a,s)=>t(s*Ni/e))}function Tn(e,t){let a=e.thighWidth??1,s=e.calfWidth??1,n=.87+.13*t/.84,r=[[-.2,.35*a,.34*a,-.01],[.15,.362*a,.355*a,-.013],[.52,.337*a,.327*a,.001],[.94,.28*a,.276*a,.025],[1.26,.233*a,.227*a,.036],[1.47,.185*a,.189*a,.041],[1.62,.176,.179,.055],[1.76,.165,.158,.041],[1.95,.179*s,.178*s,.001],[2.19,.213*s,.218*s,-.045],[2.39,.221*s,.226*s,-.058],[2.65,.197*s,.197*s,-.062],[2.91,.15*s,.161*s,-.033],[3.15,.11*s,.128*s,-.014],[3.31,.106*s,.12*s,-.002],[3.48,.116*s,.13*s,.01]];return i=>{let l=0;for(;l<r.length-2&&i>r[l+1][0];)l++;let u=r[Math.max(0,l-1)],h=r[l],c=r[l+1],o=r[Math.min(r.length-1,l+2)],d=c[0]-h[0],p=Math.max(0,Math.min(1,(i-h[0])/d)),m=p*p,f=m*p,g=[1,2,3].map(T=>(2*f-3*m+1)*h[T]+(f-2*m+p)*d*(c[T]-u[T])/(c[0]-u[0])+(3*m-2*f)*c[T]+(f-m)*d*(o[T]-h[T])/(o[0]-h[0])),E=g[0]*n;return{x:Math.max(t*(.48+.039*i),E+.01),rx:E,rz:g[1]*n,z:g[2]}}}function Ra(e,t,a=.12){let s=Math.max(1,Math.ceil((t-e)/a));return Array.from({length:s+1},(n,r)=>Mt(e,t,r/s))}function Mi(e,t,a,s,n,r=0){let{x:i,rx:l,rz:u,z:h}=e(n);return ga(32,c=>[s*(i+(l+r)*Math.sin(c)),t-n*a,h+(u+r)*Math.cos(c)])}function Ri(e,t,a,s,n,r,i,l,u){if(t==="barefoot"){e.ellipsoid([n*r,i+.115*l,.082],[.136,.115*l,.29],s,{rotation:[0,n*.07,0],sides:24,rings:12});return}let h=a.shoeColor||"#3f3240",c=a.shoeTrim||B(h,"#fff8f4",.4),o=a.shoeSole||B(h,"#1e1525",.45);if(Cs(e,t,{shoeColor:h,shoeTrim:c,shoeSole:o},s,n,r,i,l,u))return;let d=["ankle","heels","knee_boots"].includes(t),p=t==="strappy"||t==="heels",m=p?.18:d?.075:0,f=t==="sneakers"||t==="mary_janes"?.064:.037,g=p?.65:t==="slippers"?.61:.59,E=t==="slippers"||t==="sneakers"?.19:.165,T=(k,O,b)=>[n*(r+k+.08*b),i+O*l,b],R=(k,O)=>{let b=Math.cos(k),w=1+.12*b;return[E*w*Math.sin(k)*O,.115+b*g*.5*O]},W=k=>m*Math.max(0,Math.min(1,(.23-k)/.29)),C=(k,O)=>ga(36,b=>{let[w,Y]=R(b,k);return T(w,W(Y)+O(b),Y)}),U=C(1,()=>f),$=C(.98,()=>.009);if(nt(e,[U,$],o,{flip:n<0,capBottom:!0}),t!=="slippers"&&e.tube([...U,U[0]],.006,B(o,c,.43),{sides:6}),m){let k=t==="strappy"?.035:.074;e.tube([T(0,.013,-.124),T(0,m+.02,-.108)],[[k,k*.88],[k*1.2,k]],o,{sides:16})}let ee=(k,O)=>C(k,b=>f+O+.018*Math.cos(b)),me=["strappy","flats","mary_janes","slippers"].includes(t);if(me&&!s)nt(e,[ee(.95,.025),U],B(h,c,.32),{flip:n<0,capTop:!0});else if(me){let k=T(0,f+.097+m*.67,.074);e.ellipsoid(k,[E*.84,(.12+m*.3)*l,.236],s,{rotation:[.17+m*.8,n*.07,0],sides:26,rings:12})}if(t!=="strappy"){let k=ga(36,O=>{let[,b]=R(O,1),w=(1+Math.cos(O))/2,z=me||t==="loafers"?.059+.075*w**2:.13+.14*(1-w),ae=t==="slippers"?.9:.85,[v]=R(O,ae);return T(v,W(b)+f+z,.014+(b-.014)*ae)});if(nt(e,[k,ee(.995,.027),U],h,{flip:n<0}),d||t==="sneakers"||t==="loafers"||t==="slippers"){let O=ee(.45,d||t==="sneakers"?.185:.122);nt(e,[O,k],h,{flip:n<0}),e.ellipsoid(T(0,f+.12+m*.33,.11),[E*.71,.08*l,.2],h,{sides:20,rings:9})}else e.ellipsoid(T(0,f+.071,.255),[E*.9,.085*l,.152],h,{sides:22,rings:10}),e.tube([...k,k[0]],.009,c,{sides:6})}let P=(k,O,b,w=.101,Y=0)=>{let z=Ra(0,1,.08).map(ae=>T((ae-.5)*E*1.8,f+.08+W(k)+w*Math.sin(Math.PI*ae),k+(ae-.5)*Y));e.tube(z,O,b,{sides:8})};if(d){let k=t==="knee_boots"?1.59:t==="heels"?.85:.64,O=Math.ceil((k-.15)/.09),b=ae=>{let v=u(3.58-ae);return ga(32,N=>T(v.x-r+(v.rx+.024)*Math.sin(N),ae,v.z+(v.rz+.033)*Math.cos(N)))},w=Array.from({length:O+1},(ae,v)=>b(Mt(k,.15,v/O)));nt(e,w,h,{flip:n<0,capTop:!0}),e.tube([...w[0],w[0][0]],.012,c,{sides:6});let Y=b(.39);e.tube([...Y,Y[0]],.023,o,{sides:7});let z=Y[8];e.ellipsoid(z,[.014,.038*l,.04],c,{sides:10,rings:6}),e.tube(w.map(ae=>ae[16]),.008,o,{sides:5})}else if(t==="sneakers"){for(let O of[.046,.104,.162])P(O,.011,c,.148,.052),P(O,.011,c,.149,-.052);let k=Ra(-1,1,.12).map(O=>T(.095*O,.219-.047*O*O,-.126+.035*O*O));e.tube(k,.016,c,{sides:7})}else if(t==="mary_janes"||t==="loafers"){if(P(.092,t==="mary_janes"?.027:.022,t==="loafers"?c:h,.139),t==="mary_janes"){let k=[[0,.01],[.035,.01],[.035,.07],[0,.07],[0,.01]].map(([O,b])=>T(E*.88,.145+O,.052+b));e.tube(k,.009,c,{sides:7})}}else if(t==="strappy"){P(.245,.022,h);let k=ga(20,O=>T(.117*Math.sin(O),.36,.125*Math.cos(O)));e.tube([...k,k[0]],.02,c,{sides:7})}else if(t==="flats")for(let k of[-1,1])e.ellipsoid(T(k*.038,.178,.207),[.049,.023,.026],c,{rotation:[0,0,k*.35]});else t==="slippers"&&e.ellipsoid(T(0,.233,.203),[.087,.056,.078],c,{sides:14,rings:8})}function Ds(e){let t=[e[0]],a=(n,r)=>(e[n+1][r]-e[n][r])/(e[n][0]-e[n+1][0]),s=(n,r)=>{if(n===0)return a(0,r);if(n===e.length-1)return a(n-1,r);let i=a(n-1,r),l=a(n,r);return i*l>0?2*i*l/(i+l):0};for(let n=0;n<e.length-1;n++){let r=e[n],i=e[n+1],l=r[0]-i[0],u=Math.max(1,Math.ceil(l/.15));for(let h=1;h<=u;h++){let c=h/u,o=c*c,d=o*c,p=[Mt(r[0],i[0],c)];for(let m=1;m<r.length;m++)p.push((2*d-3*o+1)*r[m]+(d-2*o+c)*l*s(n,m)+(3*o-2*d)*i[m]+(d-o)*l*s(n+1,m));t.push(p)}}return t}function Wi(e,t,a,s,n,r,i,l,u,h,c,o){let d=t==="halter_gown",p=t==="one_shoulder_dress",m=d?3.29:2.11,f=u-m*h,g=[[...n,0,0],[...r,.002,0],[c(1.94),Mt(r[1],i,.68),Mt(r[2],l,.68),.004,0],[c(2.18),i,l,.008,0],[u,i*(d?1.015:1.08),l*1.07,.012,0],[u-.82*h,i*(d?.97:1.23),l*(d?1.01:1.33),.025,.06],[u-1.48*h,i*(d?.88:1.39),l*(d?.93:1.49),.039,.1]];d&&g.push([u-2.18*h,i*.91,l,.048,.17],[u-2.69*h,i*1.13,l*1.43,.07,.25]);let E=i*(d?1.58:1.54),T=l*(d?1.98:1.69),R=[f,E,T,d?.095:.073,d?.41:.18],W=[f+.038*h,E*.989,T*.989,R[3],R[4]],C=d?8:10,U=([me,P,k,O,b],w,Y=0)=>{let z=1+O*Math.cos(C*w+b),ae=d?(O/R[3])**3*.078*(1-Math.cos(w))*h:0,v=Math.sin(w),N=Math.cos(w),K=p?(O/R[3])**2*(.18+.38*v+.17*N)*h:0;return o([(P*z+Y)*v,me-ae+K,(k*z+Y)*N],v,N)},$=Ds([...g.slice(1),W]),ee=[g[0],...$,R].map(me=>ga(96,P=>U(me,P)));if(nt(e,ee.slice(0,2),B(a,s,d?.1:.3)),nt(e,ee.slice(1,-1),a),nt(e,ee.slice(-2),B(a,s,d?.2:.45),{capBottom:!0}),p){let me=n[0]-f,P=$.map(k=>{let O=Math.max(0,(n[0]-k[0])/me);return U(k,-1.1+2.13*O**1.34,.015)});e.tube(P,.014,B(a,s,.5),{sides:8})}else if(!d)for(let me of[-.43,.43,Math.PI-.43,Math.PI+.43]){let P=$.map(k=>U(k,me,.006));e.tube(P,.006,B(a,"#483545",.26),{sides:6})}return p?m-.76:m}function Ps(e,t,{hip:a,leg:s,floor:n,waist:r,hips:i,hipDepth:l,y:u,shapeContour:h,dress:c,finish:o},{garmentOnly:d=!1}={}){let p=t.wardrobe||{},m=p.bottom||"trousers",f=c?t.outfitPrimary:p.bottomColor||B(t.outfitPrimary,"#241c30",.42),g=c?t.outfitAccent:p.bottomAccent||t.outfitAccent,E=p.shoes||"loafers",T=p.legwear||"none",R=Tn(t,i),W=R(.1),C=Math.max(i+.036,W.x+W.rx+.035),U=Math.max(l+.052,W.rz+.075),$=c||/skirt|tennis/.test(m),ee={briefs:.18,denim:.55,lounge_shorts:.58,biker_shorts:1.03,court_shorts:1.22}[m],me={knee_boots:1.59,heels:.85,ankle:.64,court_high_tops:.52}[E]||0,P=3.58-(me||.145),O=ee??(me?P:3.31),b=u(1.57),w=u(1.7),Y=[b,r+.045,.385],z=[w,r+.075,.407],ae=q=>t.waistDefinition||t.hipCurve||t.bellyFullness?Ds(q):q,v=m==="tennis"?20:14,N=([q,te,ne],ye=0)=>ga(v*8,we=>{let Ee=1+ye*Math.cos(v*we),Te=Math.sin(we),pe=Math.cos(we);return h([te*Ee*Te,q,ne*Ee*pe],Te,pe)});e.finish=o;let K=["sweetheart_dress","halter_gown","one_shoulder_dress"].includes(t.outfitStyle);if(e.markPart("skirt"),K)O=Wi(e,t.outfitStyle,f,g,Y,z,C,U,a,s,u,h);else if($){O=c?t.outfitStyle==="sweater_dress"?.73:.97:m==="midi_skirt"?2.09:m==="tennis"?.41:.56;let q=["skirt","midi_skirt","tennis"].includes(m)&&!c,te=t.outfitStyle==="bodycon"?.008:q?.074:.023,ne=t.outfitStyle==="bodycon"?1.07:m==="tennis"?1.5:m==="midi_skirt"?1.48:1.33,ye=R(O),we=Math.max(l+.145,ye.rz+.17),Ee=Math.max(i*ne,(ye.x+ye.rx+.055)/(1-te)),Te=a-O*s,pe=N([Te,Ee,we],te),Me=N([Te+.045,Ee-.004,we-.004],te);nt(e,[N(Y),N(z)],c?g:B(f,g,.26));let We=[u(1.91),Mt(z[1],C,.56),Mt(z[2],U,.54),.003],ie=de=>N(de,de[3]);if(nt(e,ae([[...z,0],We]).map(ie),f),nt(e,[...ae([We,[u(2.18),C,U,te*.2],[a,Mt(C,Ee,.37),Mt(U,we,.4),te*.75]]).map(ie),Me],f,{pleats:q?v:0}),nt(e,[Me,pe],B(f,g,.44),{capBottom:!0}),m==="skirt"&&!c){let de=(b+w)*.5,oe=(Y[2]+z[2])*.5+.011,fe=[[-.065,-.032],[.065,-.032],[.065,.032],[-.065,.032],[-.065,-.032]];e.tube(fe.map(([D,J])=>h([D,de+J,oe],D/Y[1],1)),.012,g,{sides:7})}}let x=T==="sheer"?B(t.skinColor,p.legwearColor,.53):t.skinColor;for(let q of[-1,1]){e.markPart(q>0?"leftLeg":"rightLeg");let te=(Ee,Te=0)=>Mi(R,a,s,q,Ee,Te);if(!$){let Ee=([D,J,V])=>ga(32,se=>{let he=q*Math.max(0,Math.sin(se)),Z=Math.cos(se);return h([J*he,D,V*Z],he,Z)}),Te=D=>{if(m==="court_shorts")return .082+.066*Math.max(0,D);if(m==="flare_jeans")return .028+.155*Math.max(0,(D-1.55)/1.85);if(m==="pleat_trousers"){let J=R(.32).rx+.09,V=R(.32).rx*.55+.06,se=Mt(J,V,Math.min(1,Math.max(0,(D-.32)/2.99)));return Math.max(.04,se-R(D).rx)}return m==="baggy_jeans"||m==="trousers"?.052+.105*Math.max(0,Math.min(1,(D-.6)/1.8)):m==="cargo_pants"?.071+.045*Math.sin(Math.PI*Math.max(0,D)/3.58):m==="leggings"||m==="briefs"?.009:.035},pe=(D,J=0)=>{let V=Te(D);return me&&!ee&&(V*=Math.max(0,Math.min(1,(O-D)/.31))),te(D,V+J)},Me=Ee([a+.065,C,U]),We=Math.min(.32,O*.55),ie=pe(We),de=Me.map((D,J)=>D.map((V,se)=>Mt(V,ie[J][se],.46))),oe=Ra(We,O-.041).map(D=>pe(D)),fe=pe(O);if(m==="court_shorts"){let D=Ra(We,O-.046,.09).map(se=>pe(se,.009)),J=D.flatMap(se=>se.slice(6,10)),V=[];for(let se=1;se<D.length;se++)for(let he=1;he<4;he++){let Z=se*4+he;V.push([Z-5,Z-1,Z-4],[Z-4,Z-1,Z])}e.mesh(J,V,g),nt(e,[pe(O-.075,.009),pe(O-.039,.009)],g,{flip:q<0})}if(m==="pleat_trousers"){nt(e,[pe(O-.105,.015),pe(O,.015)],B(f,g,.3),{flip:q<0});for(let D of[0,1]){let J=Ra(We,O-.108,.1).map(V=>{let[se,he,Z]=pe(V)[D];return[se,he,Z+.009]});e.tube(J,D?.006:.009,B(f,g,D?.16:.4),{sides:6})}}e.finish=o,nt(e,[Ee(Y),Ee(z)],B(f,g,.22),{flip:q<0}),nt(e,[...ae([z,[u(1.94),Mt(z[1],C,.51),Mt(z[2],U,.52)],[u(2.18),C,U],[a+.065,C,U]]).map(Ee),de,...oe],f,{flip:q<0}),nt(e,[oe.at(-1),fe],B(f,g,m==="denim"||m==="baggy_jeans"?.37:.1),{flip:q<0,capBottom:!0})}if(d)continue;e.finish=0;let ne=Math.max(-.2,O-.016),ye=P+.019;if(ne<ye){let Ee={stockings:.91,knee_socks:1.8,leg_warmers:2.54,ankle_socks:2.99}[T]??ye,Te=p.legwearColor||"#ece9ec",pe=Math.min(ye,Math.max(ne,Ee));if(pe>ne&&nt(e,Ra(ne,pe).map(Me=>te(Me)),x,{flip:q<0}),pe<ye){let Me=ie=>te(ie,T==="leg_warmers"?.039+.013*Math.cos(30*ie):.012),We=Math.min(ye,pe+.08);nt(e,[Me(pe),Me(We)],B(Te,"#3a2a40",.12),{flip:q<0}),We<ye&&nt(e,Ra(We,ye,.075).map(Me),Te,{flip:q<0})}}let we=["stockings","knee_socks","ankle_socks"].includes(T)&&p.legwearColor;Ri(e,E,p,we||x,q,R(3.34).x,n,s,R)}e.finish=0}var Gs=2*Math.PI,Ro=(e,t,a)=>Math.max(t,Math.min(a,e)),Ke=e=>Math.exp(-e*e),Ea=(e,t,a)=>e+(t-e)*a;function ki(e){let t=(s,n)=>{let r=e[s],i=e[s+1];return(i[n]-r[n])/(i[0]-r[0])},a=e.map((s,n)=>[1,2,3].map(r=>{if(n===0)return t(0,r);if(n===e.length-1)return t(n-1,r);let i=t(n-1,r),l=t(n,r);return i*l>0?2*i*l/(i+l):0}));return s=>{let n=1;for(;n<e.length-1&&s>e[n][0];)n++;let r=e[n-1],i=e[n],l=i[0]-r[0],u=Ro((s-r[0])/l,0,1),h=u*u,c=h*u;return[1,2,3].map(o=>(2*c-3*h+1)*r[o]+(c-2*h+u)*l*a[n-1][o-1]+(-2*c+3*h)*i[o]+(c-h)*l*a[n][o-1])}}function _s(e){return e.chestShape?e.chestShape==="pectoral":e.genderStyle==="masculine"}function Bs(e){return .86*(.61+.39*e.chestWidth)+.09*(e.shoulderWidth-1)+.065*((e.depth??1)-1)+.13*(e.ribWidth??0)+(_s(e)?.045:0)}function Li(e,t,a){let s=e.waistDefinition??0,n=e.hipCurve??0,r=e.bellyFullness??0;if(!s&&!n&&!r)return l=>l;function i(l,u,h,c){let o=Ro(l<h?(l-u)/(h-u):(c-l)/(c-h),0,1);return o*o*(3-2*o)}return(l,u,h)=>{let c=(t-l[1])/a;if(c<=.96||c>=2.58)return l;let o=.082*s*i(c,1.08,1.49,1.96),d=.132*n*i(c,1.54,1.98,2.53),p=r*(r>0?.24:.087)*i(c,.96,1.76,2.58);return[l[0]+(d-o)*u,l[1],l[2]+(.28*d-.21*o)*h+p*Math.max(0,h)**2]}}function Fs(e,t){let{shoulder:a,length:s}=t,n=b=>a-b*s,r=t.shoulders,i=.66*e.waistWidth,l=t.hips,u=.45*(e.gluteFullness??1),h=.224*e.neckWidth,c=.18+.32*e.shoulderSlope,o=(a+.47*e.headScale)/s,d=e.depth??1,p=t.chest,m=.413*d+.034*(e.ribWidth??0),f=Ro((e.chestWidth-.7)/.68,0,1),g=_s(e),E=e.bustProjection??0,T=e.bustSpacing??0,R=g?(.042+.16*f)*(1+.55*E):(.033+.347*f)*(1+.62*E)+.048*Math.max(0,E),W=Math.min(R,.225),C=(g?.59+.06*f:.676+.117*f)-.145*(e.bustHeight??0),U=.395+.12*T,$=Math.asin(U),ee=Li(e,a,s),me=ki([[o,h*.91,h*.93,-.041],[o*.64,h*.85,h*.87,-.036],[o*.23,h*.94,h*.91,-.023],[0,h*1.23,h*1.01,-.011],[.36*c,r*.58,.29,-.014],[.8*c,r*.87,.343,-.024],[c+.036,r*.958,.36,-.031],[.42,Ea(r*.9,p,.72),m*.96,-.034],[.7,p,m*1.08,-.03],[.92,p*.994,m*1.06,-.02],[1.09,p*.957,m*.994,-.007],[1.26,Ea(p*.89,i,.32),Ea(m,.345,.32),.002],[1.43,Ea(p*.88,i,.8),Ea(m,.34,.67),.005],[1.57,i,.344,0],[1.6,i*.992,.342,0],[1.81,Ea(i,l,.36),Ea(.35,u,.39),0],[2.18,l,u,0],[2.59,l*.9,u*.91,0]]);function P(b,w,Y=0,z=0,ae=!1){let v=Math.sin(w),N=Math.cos(w),K=Math.abs(v),[x,q,te]=me(b),ne,ye=(x+Y)*v;if(N>=0){let we=ae?W:R,Ee;if(g){let ie=b-C+.1*K*K,de=Math.exp(-((ie/(ie<0?.38:.29))**4)),oe=Math.exp(-(((K-U)/.55)**4)),fe=.16*(1-z)*Ke(v/(.1+.035*T));Ee=we*(oe-fe)*de}else{let ie=U+.045*Math.tanh((b-C)*4),de=b-C+.065*K,oe=Ke(de/(de<0?.38:.325)),fe=.38+.043*T,D=Ke((v-ie)/fe)+Ke((v+ie)/fe),J=Ke(v/.19)*Ke((b-C+.06)/.27),V=we*z*.75*Ke(v/.34)*oe;Ee=we*(D*oe-.135*J)+V,ye+=.15*T*v*N*N*oe}let Te=.23-.095*K+.015*Ke((K-.7)/.16),pe=.026*Ke((b-Te)/.053)*(1-Ke(K/.13))*Ke((K-.48)/.47),Me=.025*Ke(v/.13)*Ke((b-.105)/.082),We=.023*Ke((b-1.33)/.22)*Ke(v/.56);ne=(Ee+pe-Me+We)*N*N}else{let we=.043*Ke((K-.48)/.28)*Ke((b-.51)/.34),Ee=.022*Ke(v/.13)*Ke((b-.72)/.64);ne=-(we-Ee)*N*N}return ee([ye,n(b),te+(q+Y)*N+ne],v,N)}function k(b,w){let Y=Math.cos(w);if(b<0){let N=Ro(b/o,0,1);return(.2+.1*Math.max(0,Y))*N**1.4}if(Y<=0)return 0;let z=Math.abs(Math.sin(w)),ae=(g?.012+.018*f:.038+.115*f)*(1+.2*E-.2*T)*Ke(z/(.095+.025*f))*Ke((b-C+.018)/.24),v=.033*Ke(z/.67)*Ke((b-.25+.09*z)/.048);return(ae+v)*Y*Y}function O(b,w,Y){let z=Math.cos(w);if(z<=0)return 0;let ae=Math.abs(Math.sin(w));if(g){let K=C+.27-.1*ae*ae;return R*.23*(1-.7*Y)*z*z*Ke((ae-U)/.48)*Ke((b-K)/.1)}let v=(ae-U)/.45,N=C+.16+.14*Math.max(0,1-v*v);return Math.min(R,.55)*.38*(1-.69*Y)*z*z*Ke(v)*Ke((b-N)/.14)}return{y:n,shoulders:r,waist:i,hips:l,hipDepth:u,neck:h,slope:c,chest:p,neckTop:o,bustCenter:C,bustAngle:$,softenNormals:W<R,section:me,ring:P,occlusion:k,fabricShade:O,shapeContour:ee}}function Wo(e,t,a,s,n,{shading:r=null,normalRing:i=null,rows:l=28,sides:u=88}={}){let h=[],c=[],o=i?[]:h,d=r?[]:null;for(let p=0;p<=l;p++)for(let m=0;m<u;m++){let f=m<u/2?Gs*m/u:Gs*(m-u)/u,g=Ea(a(f),s(f),p/l);if(h.push(t(g,f)),i&&o.push(i(g,f)),r&&d.push(r(g,f)),p>0){let E=(p-1)*u+m,T=(p-1)*u+(m+1)%u;c.push([E,E+u,T],[T,E+u,T+u])}}e.mesh(h,c,n,o,d)}var sa=Math.PI*2,De=(e,t,a)=>e+(t-e)*a,na=(e,t,a)=>{let s=Math.max(0,Math.min(1,(a-e)/(t-e)));return s*s*(3-2*s)},ra=e=>Math.acos(Math.max(-1,Math.min(1,Math.cos(e)))),Ks={dinner_jacket:{dress:!1,sleeve:"long",untucked:!0,neckline(e){return-.055+.12*Math.max(0,Math.cos(e))**3},hem(e){return 1.92+.12*Math.sin(e)**2}},rugby_shirt:{dress:!1,sleeve:"short",neckline(e){return-.045+.19*Math.max(0,Math.cos(e))**5}},western_shirt:{dress:!1,sleeve:"long",neckline(e){return-.015+.2*Math.max(0,Math.cos(e))**2}},wrap_work_jacket:{dress:!1,sleeve:"long",untucked:!0,neckline(e){return .02+.47*Math.max(0,1-ra(e)/1.02)},hem(e){return 2.04+.1*Math.sin(e)**2}},tailored_waistcoat:{dress:!1,sleeve:"long",neckline(e){return-.03+.15*Math.max(0,Math.cos(e))**3}},field_overshirt:{dress:!1,sleeve:"long",untucked:!0,hem(e){return 1.8+.16*Math.cos(e)**2},neckline(e){return-.035+.22*Math.max(0,Math.cos(e))**4}},contrast_henley:{dress:!1,sleeve:"short",neckline(e){return .068+.18*Math.max(0,Math.cos(e))**3}},mariner_blouse:{dress:!1,sleeve:"short",neckline(e){return .06+.53*Math.max(0,1-ra(e)/1.14)}},one_shoulder_dress:{dress:!0,sleeve:"none",neckline(e){return .075+.54*(1-na(-.45,.72,Math.sin(e)))+.04*Math.cos(e)**2}},track_jacket:{dress:!1,sleeve:"long",neckline(e){return-.105+.11*Math.max(0,Math.cos(e))**12}},sweetheart_dress:{dress:!0,sleeve:"none",neckline(e){let t=ra(e);return .59+.2*Math.exp(-((t/.23)**2))-.19*Math.exp(-(((t-.55)/.39)**2))+.055*na(1.75,2.93,t)}},wrap_blouse:{dress:!1,sleeve:"long",neckline(e){let t=ra(e);return .098+.71*Math.max(0,1-t/1.14)**1.27+.09*na(1.72,2.95,t)}},square_knit:{dress:!1,sleeve:"short",neckline(e){let t=ra(e);return .097+.42*(1-na(.45,.81,t))+.19*na(2.24,2.69,t)}},halter_gown:{dress:!0,sleeve:"none",neckline(e){let t=ra(e);return .006+.82*Math.max(0,1-t/.61)+.645*na(.78,1.47,t)+.09*na(1.75,3,t)}}};function In(e){return Object.hasOwn(Ks,e)?Ks[e]:null}function ht(e,t,a,s){let n=[],r=[];for(let i=0;i<=t;i++)if(n.push(...a(i/t)),i){let l=i*2;r.push([l-2,l,l-1],[l-1,l,l+1])}e.mesh(n,r,s)}function gt(e,t,a,s,n,r=0){ht(e,96,i=>{let l=sa*i,u=t(l)+r;return[a(u,l,.025),a(u+s,l,.026)]},n)}function Ct(e,t,a,s,n=.006,r=.032){let i=Array.from({length:39},(l,u)=>{let[h,c]=a(u/38);return t(h,c,r)});e.tube(i,n,s,{sides:7})}function vi(e,t,a,s,n){let r=c=>a(c,Math.PI/2)[0],l=Math.sin(.56)*r(t(.56)),u=r(t(.56))*.034,h=(c,o,d)=>{let p=l+c*u,m=0,f=.36;for(let g=0;g<12;g++){let E=(m+f)/2;r(E)<p?m=E:f=E}return g=>{let E=g>.5,T=t(E?Math.PI-.56:.56)+.038,R=De(f,T,Math.cos(Math.PI*g)**2),W=Math.asin(Math.min(1,p/r(R)));return a(R,o*(E?Math.PI-W:W),d)}};for(let c of[-1,1]){let o=h(-1,c,.009),d=h(1,c,.009);ht(e,64,f=>[o(f),d(f)],s);let p=h(-.83,c,.011),m=h(-.57,c,.011);ht(e,64,f=>[p(f),m(f)],n)}}function oo(e,t,a,s,n){ht(e,72,r=>[t(a,sa*r,.032),t(a+s,sa*r,.033)],n)}function Oa(e,t,a,s,n,r,i,l=.044){let u=[],h=[],c=Math.max(16,Math.ceil(16*Math.abs(s-a))),o=12;for(let d=0;d<=o;d++)for(let p=0;p<=c;p++){let m=De(a,s,p/c);if(u.push(t(De(n(m),r(m),d/o),m,l)),p&&d){let f=u.length-1;h.push([f-c-2,f-1,f-c-1],[f-c-1,f-1,f])}}e.mesh(u,h,i)}function no(e,t,a,s,n,r,i,l=.064){ht(e,56,u=>{let h=De(a,s,u),c=n(u),o=r(u);return[t(h,c-o,l),t(h,c+o,l)]},i)}function Vs(e,t,a){let s=t.outfitStyle,n=In(s);if(!n)return;let{ring:r}=a,i=t.outfitPrimary,l=t.outfitAccent,u=B(i,l,.62),h=B(i,"#292032",.24),c=n.neckline;if(s==="dinner_jacket"){let o=B("#faf1e2",i,.06);Oa(e,r,-.98,.98,c,g=>c(g)+.89*Math.max(0,1-Math.abs(g)/.98),o);for(let g of[-1,1]){no(e,r,.02,1.14,E=>g*De(.95,-.05,E),E=>.034+.22*Math.sin(Math.PI*E)**.8,l,.082),Ct(e,r,E=>[1.34-.085*E,g*De(.43,1.08,E)],l,.023,.08);for(let E of[1.12,1.39])e.ellipsoid(r(E,g*.255,.083),[.041,.041,.022],B(i,l,.68),{sides:12,rings:7})}Oa(e,r,.42,.92,g=>.68-.13*Math.abs(Math.sin((g-.42)*11)),()=>.73,o,.079),Ct(e,r,g=>[.73-g*.02,.4+g*.55],l,.019,.089);let[p,m,f]=r(.193,0,.115);for(let g of[-1,1]){let E=[[0,0,.012],[.21,.086,-.012],[.22,.013,-.005],[.2,-.078,0],[.05,-.029,.015],[.105,.012,.039]];e.mesh(E.map(([T,R,W])=>[p+g*T,m+R,f+W]),[[0,1,5],[1,2,5],[2,3,5],[3,4,5],[4,0,5]],l)}e.ellipsoid([p,m,f+.028],[.043,.043,.03],l,{sides:12,rings:6})}else if(s==="rugby_shirt"){for(let o of[.43,1.04])Oa(e,r,0,sa,()=>o,()=>o+.26,l),gt(e,()=>o+.3,r,.03,l);for(let o of[-1,1])Oa(e,r,o<0?-1.36:.025,o<0?-.025:1.36,c,d=>c(d)+.048+.25*(1-Math.abs(Math.abs(d)-.48)/1.04),t.outfitSecondary,.067);no(e,r,c(0),.5,()=>0,()=>.066,B(i,l,.65),.076);for(let o of[.24,.37])e.ellipsoid(r(o,0,.087),[.022,.022,.015],l,{sides:10,rings:5})}else if(s==="western_shirt"){let o=d=>.34+.24*Math.max(0,1-Math.abs(ra(d)-.63)/.52)+.2*na(2.26,Math.PI,ra(d));Oa(e,r,0,sa,c,o,B(i,l,.48)),gt(e,o,r,.033,l);for(let d of[-1,1]){let p=g=>.74+.09*Math.abs(Math.sin((Math.abs(g)-.32)*9.8)),m=d<0?-.98:.32,f=d<0?-.32:.98;Oa(e,r,m,f,()=>.7,p,B(i,l,.45),.061),Ct(e,r,g=>{let E=De(m,f,g);return[p(E),E]},l,.009,.069),Oa(e,r,d<0?-1.15:.025,d<0?-.025:1.15,c,g=>c(g)+.02+.26*Math.max(0,1-Math.abs(Math.abs(g)-.59)/.55),i,.073)}no(e,r,c(0),1.57,()=>0,()=>.054,B(i,l,.17),.067);for(let d of[.29,.54,.79,1.04,1.29,1.54])e.ellipsoid(r(d,0,.079),[.029,.029,.018],B(l,"#fff9e2",.64),{sides:10,rings:6})}else if(s==="wrap_work_jacket"){gt(e,c,r,.128,l),no(e,r,c(0)+.058,1.44,o=>.92*o,()=>.105,l),Oa(e,r,0,sa,o=>1.34+.041*Math.sin(o),o=>1.55+.041*Math.sin(o),l,.072);for(let[o,d]of[[.3,1.92],[-.16,1.83]])no(e,r,1.45,d,p=>.92+o*p,p=>.055-.017*p,l,.096);e.ellipsoid(r(1.46,.92,.102),[.075,.081,.052],B(l,i,.32),{sides:14,rings:8}),gt(e,o=>n.hem(o)-.035,r,.029,B(i,l,.65))}else if(["tailored_waistcoat","field_overshirt","contrast_henley"].includes(s)){let o=s==="tailored_waistcoat",d=s==="contrast_henley",p=o?[.77,.97,1.17,1.37]:d?[.31,.43,.55]:[.32,.58,.84,1.1,1.36],m=o?l:B(i,d?l:t.outfitSecondary,.32),f=d?.6:n.hem?.(0)??1.56;if(ht(e,48,g=>{let E=De(c(0),f,g);return[r(E,-.054,.054),r(E,.054,.054)]},o?h:m),o)for(let g=0;g<12;g++)ht(e,48,E=>{let T=De(-1.25,1.25,E),R=c(T)+.58*(1-Math.abs(T)/1.25);return[r(De(c(T),R,g/12),T,.061),r(De(c(T),R,(g+1)/12),T,.061)]},l);for(let g of[-1,1])if(d)for(let E=0;E<8;E++)ht(e,40,T=>{let R=De(.85,Math.PI-.7,T),W=.02+.54*Math.sin(Math.PI*T);return[r(c(R)+W*E/8,g*R,.04),r(c(R)+W*(E+1)/8,g*R,.04)]},l);else{ht(e,36,T=>{let R=g*De(.045,1.26,T),W=.245*(1-Math.abs(2*T-1));return[r(c(R),R,.074),r(c(R)+.034+W,R,.074)]},o?B(l,i,.18):m);let E=o?1.22:.62;if(!o)for(let T=0;T<6;T++)ht(e,27,R=>{let W=g*De(.28,.92,R),C=.29+.065*Math.sin(Math.PI*R);return[r(E+C*T/6,W,.045),r(E+C*(T+1)/6,W,.045)]},B(i,l,.2));ht(e,28,T=>{let R=g*De(.27,.95,T),W=E-(o?.115*T:0);return[r(W,R,.065),r(W+(o?.036:.08+.04*Math.sin(Math.PI*T)),R,.065)]},o?B(i,l,.4):h)}gt(e,c,r,d?.052:.026,d?l:m),n.untucked&&gt(e,g=>n.hem(g)-.026,r,.024,B(i,l,.2));for(let g of p)e.ellipsoid(r(g,0,.077),[.032,.031,.019],o?l:h,{sides:10,rings:6})}else if(s==="mariner_blouse"){let o=d=>{let p=ra(d);return .19+.57*Math.max(0,1-p/1.1)+.57*na(1.36,2.22,p)};for(let d=0;d<10;d++)ht(e,112,p=>{let m=p*sa,f=c(m),g=o(m);return[r(De(f,g,d/10),m,.035),r(De(f,g,(d+1)/10),m,.035)]},B(i,l,.47));for(let d of[.04,.09])ht(e,112,p=>{let m=p*sa,f=o(m)-d;return[r(f,m,.046),r(f+.018,m,.046)]},i);for(let d of[-1,1])ht(e,40,p=>{let m=d*(.035+.235*p),f=.61+.47*p,g=.06*(1-.64*p);return[r(f,m-g,.06),r(f+.026*p,m+g,.059)]},l);e.ellipsoid(r(.62,0,.055),[.061,.055,.044],B(l,i,.18),{sides:14,rings:9}),oo(e,r,1.515,.057,B(i,l,.3))}else if(s==="one_shoulder_dress"){gt(e,c,r,.071,B(i,l,.42)),gt(e,c,r,.017,l,.009);for(let d=0;d<3;d++){let p=.55+.24*d;Ct(e,r,m=>[De(p,1.36+.028*d,m)+.12*Math.sin(Math.PI*m),De(.73,-.95,m)],B(i,l,.18),.014)}let o=r(1.395,-.95,.07);e.ellipsoid(o,[.07,.064,.045],l,{sides:15,rings:9})}else if(s==="track_jacket"){let o=d=>.38+.39*Math.abs(Math.cos(d))**3;gt(e,o,r,.135,l),gt(e,o,r,.023,B(i,"#222438",.54),.146),gt(e,c,r,.032,l),ht(e,50,d=>{let p=De(c(0),1.56,d);return[r(p,-.031,.057),r(p,.031,.057)]},h),Ct(e,r,d=>[De(c(0),1.57,d),0],B(l,"#b3b7bd",.42),.01,.064),e.ellipsoid(r(.35,0,.078),[.034,.063,.024],l,{sides:12,rings:8});for(let d of[-1,1])Ct(e,r,p=>[1.11+.24*p,d*(.68-.32*p)],h,.017);oo(e,r,1.47,.095,B(i,"#332d43",.35))}else if(s==="sweetheart_dress"){vi(e,c,r,i,u),gt(e,c,r,.027,u);for(let o of[-1,1])for(let d of[!1,!0]){let p=m=>{let f=.48+.15*Math.sin(Math.PI*m)-.12*m;return o*(d?Math.PI-f:f)};Ct(e,r,m=>[De(c(p(0))+.027,1.57,m),p(m)],h,.009)}oo(e,r,1.51,.045,u)}else if(s==="wrap_blouse"){gt(e,c,r,.045,B(i,l,.34));let o=m=>[De(c(0),1.49,m),De(0,1.04,m)];ht(e,56,m=>{let[f,g]=o(m);return[r(f,g,.038),r(f+.055,g,.035)]},B(i,l,.34)),Ct(e,r,o,h,.006,.044);let d=B(i,l,.47);oo(e,r,1.39,.116,d);let p=r(1.451,1.06,.055);e.ellipsoid(p,[.059,.048,.052],l,{sides:14,rings:9});for(let m of[-1,1])ht(e,23,f=>{let g=De(1.47,1.597,f),E=1.06+m*.29*f;return[r(g,E-.029,.053),r(g+.012,E+.029,.052)]},d)}else if(s==="square_knit"){gt(e,c,r,.065,B(i,l,.47)),gt(e,c,r,.015,l,.047),oo(e,r,1.48,.079,B(i,l,.34));for(let o of[-1,1])for(let d of[.52,.57]){let p=o*d;Ct(e,r,m=>[De(c(p)+.073,1.479,m),p+o*.026*Math.sin(Math.PI*m)],B(i,l,.24),.006)}}else{ht(e,88,d=>{let p=De(.64,sa-.64,d);return[r(-.034,p,.013),r(.018,p,.013)]},i),gt(e,c,r,.022,u);for(let d of[-1,1])Ct(e,r,p=>[De(.57,1.5,p),d*De(.64,.12,p)],B(i,l,.25),.008),Ct(e,r,p=>[De(.64,1.5,p),d*De(.82,.23,p)],h,.007);let o=r(1.5,0,.052);e.ellipsoid(o,[.075,.04,.022],l,{sides:16,rings:8})}}function bn(e){let t=-.57*e.headScale-.39*e.neckLength,a=e.torsoLength*e.bodyScale,s=t-2.59*a,n=(e.legLength??1)*e.bodyScale,r=.96*e.shoulderWidth,i=.84*e.hipWidth,l=e.posture==="confident"||e.posture==="presenter",u=(e.armLength??1)*e.bodyScale,h=t-(.18+.32*e.shoulderSlope)*a,c={posed:l,reach:u,root:h,elbow:[r+.16,h-1.28*u,.042],wrist:[r+(l?-.24:.2),h-(l?2.36:2.58)*u,.17+(l?.3:0)]};return{shoulder:t,shoulders:r,length:a,hip:s,hips:i,leg:n,arm:c,chest:Bs(e),floor:s-3.58*n}}function zs(e,t,a){let s=[];for(let n=1;n+1<t.length;n++)s.push([0,n,n+1]);e.mesh(t,s,a)}function Yi(e,t,a,s,n,r){for(let i of[-1,1])zs(e,[[0,0,0],[.93,.36,-.06],[1,.02,-.1],[.85,-.36,-.04],[.2,-.14,.1]].map(([u,h,c])=>[t+i*u*n,a+h*n,s+c*n]),r),zs(e,[[t,a,s],[t+i*n*.45,a-n*.9,s-.01],[t+i*n*.72,a-n*.69,s-.015]],r);e.ellipsoid([t,a,s+.01],[n*.21,n*.2,n*.14],r)}var Sn=.88;function Hn([e,t,a],s,n,r,i,l){let u=Math.cos(Sn),h=Math.sin(Sn);return[e+s*(r*u-l*h)*n,t+i*n,a-(r*h+l*u)*n]}function Ui(e,t,a,s,n){let r=(u,h,c)=>Hn(t,a,s,u,h,c),i=(u,h,c)=>[u*s,h*s,c*s];e.ellipsoid(r(0,-.115,.019),i(.102,.168,.079),n,{rotation:[.12,a*Sn,a*.06]});let l=a<0?"right":"left";for(let[u,h]of[.159,.181,.167,.133].entries()){u<2&&e.markPart(l+(u===0?"Index":"Fingers"));let c=-.066+u*.044,o=[r(c,-.194,.018),r(c*1.05,-.23-h*.33,.023),r(c*1.03,-.214-h*.87,.053),r(c*.96,-.211-h,.069)];e.tube(o,[.03,.025,.022,.012].map(d=>d*s),n,{sides:10})}e.markPart(l+"Thumb"),e.tube([r(-.061,-.072,.006),r(-.112,-.134,.046),r(-.135,-.196,.081),r(-.123,-.239,.095)],[.046,.04,.031,.013].map(u=>u*s),n,{sides:12})}function Lt(e,t,a,s,n=.025){let r=[],i=[];function u(h,c,o){let d=r.length/13;for(let p=0;p<=12;p++){r.push(t(h,c+(o-c)*p/12,n));let m=r.length-1;d&&p&&i.push([m-12-2,m-1,m],[m-12-2,m,m-12-1])}}u(...a[0]);for(let h=1;h<a.length;h++){let[c,o,d]=a[h-1],[p,m,f]=a[h],g=Math.max(1,Math.ceil(Math.abs(p-c)/.075));for(let E=1;E<=g;E++){let T=E/g;u(c+(p-c)*T,o+(m-o)*T,d+(f-d)*T)}}e.mesh(r,i,s)}function Ci(e){let t=["tee","sweater","sweater_dress","apron","oversized_tee"].includes(e);return a=>{let s=Math.max(0,Math.cos(a)),n=Math.abs(a),r=.57+.16*Math.exp(-((n/.255)**2))-.13*Math.exp(-(((n-.56)/.38)**2));switch(e){case"satin":case"cocktail":case"corset_top":case"bodycon":return r;case"wrap_dress":return .09+.7*Math.max(0,1-n/1.2)**1.12+.11*Math.max(0,-Math.cos(a));case"peasant_blouse":case"sleeved":return .13+.42*s**3+.16*Math.max(0,-Math.cos(a));case"scoop":return .08+.48*s**3;case"sweater":return-.018+.12*s**2;case"camisole":case"bra":return .54+.18*s**4-.1*Math.exp(-(((n-.54)/.27)**2));case"halter":return .51+.23*Math.max(0,1-n/.62);case"overall_dress":return .1+.2*s**2;default:return t?.04+.22*s**2:-.018}}}function Di(e,t,a,s,n){let i=["camisole","bra","satin"].includes(t)?.041:.1,l=t==="halter",u=[],h=[];for(let c of[-1,1]){let o=u.length;for(let d=0;d<=44;d++){let p=d/44,m=.54+(Math.PI-1.08)*p,f=l?.023:.08,g=p<.5?s(c*.54):s(c*(Math.PI-.54)),E=f+(g+.02-f)*Math.abs(2*p-1)**1.6;for(let T of[-1,1])u.push(a(E+T*.12*i*Math.sin(m)**3,c*(m+T*i*Math.cos(m)),.017));if(d){let T=o+d*2;h.push([T-2,T,T-1],[T-1,T,T+1])}}}e.mesh(u,h,n)}function Pi(e,t,a,s){let{outfitStyle:n,outfitPrimary:r,outfitSecondary:i,outfitAccent:l}=t,u=B(r,"#30283d",.27);if(n==="apron"){Lt(e,a,[[.48,-.49,.49],[.68,-.5,.5],[1.04,-.57,.57],[1.57,-.89,.89],[2.18,-.96,.96],[2.59,-.98,.98],[2.83,-.98,.98]],i,.14);for(let c of[-1,1]){let o=[[.02,.84],[.18,.46],[.32,.46],[.49,.47]].map(([d,p])=>a(d,c*p,.14));e.tube(o,.035,i)}Lt(e,a,[[.77,-.3,.3],[1.02,-.29,.29],[1.11,-.21,.21]],B(i,r,.22),.16),Lt(e,a,[[.78,-.3,.3],[.82,-.3,.3]],l,.18);let h=s(1.54,Math.PI,.025);for(let c of[-1,1]){let o=[[0,.02],[.24,.1],[.39,.025],[.22,-.03],[0,.02],[.2,-.43]];e.tube(o.map(([d,p])=>[c*d,h[1]+p,h[2]-.04]),.023,i,{sides:8})}}else if(n==="hoodie"){for(let h of[-1,1]){let c=[[.15,.36],[.29,.31],[.48,.28],[.64,.25],[.82,.3]].map(([o,d])=>a(o,h*d,.079));e.tube(c,.015,i,{sides:8}),e.tube(c.slice(-2),.021,l,{sides:8})}Lt(e,a,[[1.16,-.41,.41],[1.37,-.7,.7],[1.56,-.69,.69]],u,.029)}else if(["shirt","blouse","polo","polo_knit"].includes(n)){let h=n==="blouse",c=h||n==="shirt",o=[.24,.5,.67,.81];c&&o.push(1.03,1.34,1.59),Lt(e,a,o.map(d=>[d,-.038,.038]),h?B(r,l,.29):u);for(let d of c?[.46,.71,.96,1.21,1.46]:[.46,.69])e.ellipsoid(a(d,0,.05),[.024,.024,.013],h?B(l,"#9c7176",.32):i,{sides:12,rings:6});n==="shirt"&&Lt(e,a,[[.61,-.7,-.33],[.84,-.68,-.34],[.91,-.5,-.49]],B(r,i,.2),.035)}else if(n==="tee")for(let[h,c,o]of[[.19,l,.009],[.088,i,.014]]){let d=Array.from({length:25},(p,m)=>{let f=Math.PI*m/24,g=h*1.14*Math.sin(f);return[.78-h*Math.cos(f),-g,g]});Lt(e,a,d,c,o)}else if(n==="cyber"){let h=[];for(let o=0;o<=32;o++){let d=-.7+o*1.4/32,p=.6-.56*Math.max(0,Math.abs(d)-.2);h.push(a(p,d,.027))}e.tube(h,.019,l,{sides:8});let c=a(.6,0,.034);e.ellipsoid(c,[.096,.096,.022],B(r,l,.44)),e.ellipsoid([c[0],c[1],c[2]+.016],[.054,.054,.014],l)}}function qs(e,t,a=Ps){e.markPart("torso");let s=bn(t),{shoulder:n,hip:r,length:i,leg:l,floor:u}=s,h=t.wardrobe||{},c=t.outfitStyle,o=t.outfitPrimary,d=t.outfitAccent,p=t.outfitSecondary,m=B(t.skinColor,"#b5cde0",(t.synthFinish||0)*.28),f=h.outerwear||"none",g=Fs(t,s),{shoulders:E,waist:T,hips:R,hipDepth:W,neck:C,slope:U,y:$}=g,ee=In(c),me=["blazer","suit_tie","jacket","cardigan","vest"].includes(c),P=ee?ee.sleeve==="none":["satin","cocktail","sleeved","bodycon","halter","camisole","corset_top","bra","wrap_dress","overall_dress"].includes(c),k=ee?ee.dress:["satin","cocktail","sleeved","bodycon","wrap_dress","overall_dress","sweater_dress"].includes(c),O=["blouse","shirt","blazer","suit_tie","polo","polo_knit","vest","overall_dress"].includes(c),b=me?p:o,w=f!=="none"?h.outerColor:o,Y=me||f!=="none",z={knit:1,satin:2,velvet:3,denim:4},ae=z[h.topFabric]||0,v=ee?.neckline??Ci(c),N=ee?.hem??(()=>1.6),K=ee?.untucked||["hoodie","oversized_tee","sweater","sweater_dress","peasant_blouse"].includes(c)?.98:P||ee?.22:.68,x=ie=>.014+(ee?.untucked?.13*Math.min(1,Math.max(0,ie-.56)):0),q=(ie,de,oe=0)=>g.ring(ie,de,x(ie)+oe,K),te=(ie,de,oe=.025)=>q(ie,Math.asin(Math.max(-1,Math.min(1,de))),oe);e.finish=0;let ne=g.softenNormals?(ie,de)=>g.ring(ie,de,0,0,!0):null,ye=g.softenNormals?(ie,de)=>g.ring(ie,de,x(ie),K,!0):null;Wo(e,g.ring,()=>g.neckTop,v,m,{shading:g.occlusion,normalRing:ne,rows:31}),ee?.hem&&!ee.untucked&&Wo(e,g.ring,N,()=>1.6,m,{shading:g.occlusion,rows:14}),e.finish=ae,Wo(e,q,v,N,b,{normalRing:ye,shading:(ie,de)=>g.fabricShade(ie,de,K)});let we=[],Ee=[],Te=[],pe=88;for(let ie=0;ie<pe;ie++){let de=ie<pe/2?Math.PI*2*ie/pe:Math.PI*2*(ie-pe)/pe,oe=v(de);we.push(g.ring(oe,de),q(oe,de)),Te.push(q(oe,de,.002));let fe=2*ie,D=2*((ie+1)%pe);Ee.push([fe,fe+1,D],[D,fe+1,D+1])}if(e.mesh(we,Ee,b),!ee&&!O&&v(0)>0){let ie=c==="sweater";e.tube([...Te,Te[0]],ie?.042:.011,ie?B(b,"#dad7dd",.16):B(b,d,.36),{sides:8})}["camisole","bra","satin","halter","overall_dress"].includes(c)&&Di(e,c,g.ring,v,b),Pi(e,t,te,q),ee&&Vs(e,t,{point:q,ring:q,front:te,skinRing:g.ring,neckline:v});let Me=te;if(Y){let ie=f==="trench"?2.59+.8/i:f==="bolero"?1.02:2.1,de=f==="none"?Z=>.009+.52*Math.max(0,1-Math.max(0,Z)/(c==="suit_tie"?1.31:1.08)):Z=>.34+.39*Math.exp(-Math.max(0,Z)*2),oe=(Z,X,ge=0)=>{let Oe=Math.max(0,Z-1.42),ke=.068+.106*Math.min(1,Oe*1.7)+(f==="trench"?.12*Oe:0);return g.ring(Z,X,ke+ge,1.12)},fe=(Z,X,ge=.025)=>oe(Z,Math.asin(Math.max(-1,Math.min(1,X))),ge),D=[],J=[],V=[],se=44,he=64;e.finish=z[f==="cardigan"?"knit":"cotton"]||0;for(let Z=0;Z<=se;Z++){let X=-.022+(ie+.022)*Z/se,ge=de(X);V.push([X,ge]);for(let Oe=0;Oe<=he;Oe++){let ke=ge+(2*Math.PI-2*ge)*Oe/he;D.push(oe(X,ke));let be=Z*(he+1)+Oe;Z&&Oe&&J.push([be-he-2,be-1,be-he-1],[be-he-1,be-1,be])}}e.mesh(D,J,w),Me=fe;for(let Z of[-1,1]){let X=V.map(([ge,Oe])=>oe(ge,Z*Oe,.002));if(e.tube(X,c==="cardigan"?.029:.014,B(w,d,c==="jacket"?.58:.17)),f==="none"){if(c==="blazer"||c==="suit_tie")Lt(e,(Oe,ke,be)=>fe(Oe,Z*(Math.sin(de(Oe))+ke),be),[[.03,0,.13],[.2,0,.29],[.31,0,.16],[.37,0,.27],[.67,0,.18],[1.06,0,.012]],B(w,"#d6d4e7",.16));else if(c==="cardigan"&&Z===1)for(let ge of[1.12,1.45,1.78])e.ellipsoid(fe(ge,.02,.048),[.033,.034,.017],d,{sides:12,rings:6});else if(c==="jacket")for(let ge=.42;ge<2;ge+=.065){let Oe=Math.sin(de(ge));e.tube([fe(ge,Z*Oe,.029),fe(ge,Z*(Oe+.037),.029)],.007,d,{sides:5})}}}}for(let ie of[-1,1]){e.markPart(ie>0?"leftArm":"rightArm");let{reach:de,root:oe,elbow:fe}=s.arm,D=.235*t.armThickness,J=[ie*s.arm.wrist[0],s.arm.wrist[1],s.arm.wrist[2]],V=(ge,Oe,ke,be=1)=>{let Le=(ge-fe[1])/(J[1]-fe[1]);return[ge,Oe,ke,fe[2]+(J[2]-fe[2])*Le,be*(fe[0]+(Math.abs(J[0])-fe[0])*Le)]},se=[[$(U-.08),.05,.08,-.01,E*.78],[$(U-.03),.38,.51,-.01,E*.83],[$(U+.036),.65,.77,0,E*.89],[oe-.15*de,.89,.98,0,E*.95],[oe-.32*de,1,1.1,0,E+.025],[oe-.49*de,.97,1.06,0,E+.064],[oe-.93*de,.79,.88,.011,E+.13],[fe[1],.67,.73,fe[2],fe[0]],V(oe-1.57*de,.77,.79),V(oe-1.76*de,.75,.76),[J[1],.435,.53,J[2],Math.abs(J[0])]].map(([ge,Oe,ke,be,Le])=>[ge,D*Oe,D*ke,be,Le*ie]);e.finish=0;let he=f!=="none"&&!["puffer_vest","shawl"].includes(f),Z=ee?.sleeve==="long"||he||me||["blouse","shirt","sweater","sweater_dress","hoodie","peasant_blouse","turtleneck","cyber"].includes(c),X=!P||he||c==="sleeved";if((!X||!Z)&&e.loft(X?se.slice(5):se,m,{sides:22}),X){let ge=(Z?se:se.slice(0,6)).map(([Se,Ue,$e,Q,dt],Tt)=>{let Kt=["blouse","peasant_blouse","hoodie","sweater","wrap_work_jacket"].includes(c)&&Tt>1&&Tt<10?1.21:1.09;return[Se+.014,Ue*Kt+.009,$e*Kt+.01,Q,dt]}),ke=he||me&&c!=="vest"?w:c==="tailored_waistcoat"||c==="contrast_henley"?d:b;e.finish=ae;let[be,Le,ve,Ge,Ye]=ge.at(-1),ze=Z?.13:.048;if(Z&&ge.splice(-1,0,V(be+.18,Le*1.29,ve*1.28,ie)),e.loft(ge,ke,{sides:22}),!he&&c==="rugby_shirt"){let Se=ge.slice(-2).map(([Ue,$e,Q,dt,Tt])=>[Ue,$e+.006,Q+.006,dt,Tt]);e.loft(Se,d,{sides:22})}if(!he&&c==="western_shirt")for(let Se of[.042,.108])e.ellipsoid([Ye+ie*Le*.75,be+Se,Ge+ve*.87],[.022,.022,.014],d,{sides:10,rings:5});if(!he&&c==="track_jacket")for(let Se of[-.18,.24]){let Ue=ge.slice(2).map(([$e,Q,dt,Tt,It])=>[It+ie*(Q+.005)*Math.sqrt(1-Se*Se),$e,Tt+dt*Se]);e.tube(Ue,.013,d,{sides:7})}let qe=Z?1.1:1.009;e.loft([Z?V(be+ze,Le*1.28,ve*1.28,ie):[be+ze,Le*1.024,ve*1.024,Ge,Ye],[be-.01,Le*qe,ve*qe,Ge,Ye]],B(ke,d,.32),{sides:22})}e.finish=0,Ui(e,J,ie,t.handSize??1,m)}e.markPart("torso");let We=n+.017;if(c==="turtleneck"||c==="hoodie"||t.neckwear==="scarf"){let ie=t.neckwear==="scarf",de=C+(ie||c==="hoodie"?.14:.025);e.loft([[$(.18),de*1.22,de],[We+.01,de*1.15,de*1.08],[We+(c==="turtleneck"&&!ie?.2:.13),de*.95,de*.93]],ie?t.neckwearColor:o),c==="hoodie"&&e.ellipsoid([0,$(.25),-.37],[.58,.48,.26],o)}else if(O){let ie=me?p:B(b,d,.15);for(let de of[-1,1]){let oe=(D,J,V)=>te(D,de*J,V),fe=[[0,.52,.91],[.065,.25,.89],[.14,.07,.75],[.2,.08,.64],[.34,.42,.43]];Lt(e,oe,fe,ie,Y?.018:.033),!Y&&e.tube(fe.slice(1).map(([D,,J])=>oe(D,J,.045)),.009,B(ie,d,.65),{sides:7})}}if(c==="suit_tie"&&t.neckwear!=="bowtie"){let ie=te;Lt(e,ie,[[.26,-.052,.052],[.88,-.115,.115],[1.14,-.115,.115],[1.23,-.004,.004]],d,.039),Lt(e,ie,[[.175,-.064,.064],[.212,-.105,.105],[.3,-.056,.056]],B(d,"#352738",.13),.054)}else if(t.neckwear==="bowtie"||c==="blouse"&&t.neckwear==="none"){let ie=te(.23,0,.04);Yi(e,...ie,.26,t.neckwear==="bowtie"?t.neckwearColor:d)}else if(["necklace","pendant","pearls","lanyard","choker"].includes(t.neckwear)){let ie=t.neckwearColor;if(t.neckwear==="choker")e.loft([[We+.115,C*1.01,C*.97],[We+.19,C,C*.97]],ie);else{let de=t.neckwear==="lanyard",oe=[];for(let fe=0;fe<=24;fe++){let D=fe*Math.PI*2/24,J=(Math.cos(D)+1)/2,V=We+.11-J*(de?.84:.38),se=Math.sin(D)*C*1.42,he=(n-V)/i,Z=g.section(he)[0],X=Math.cos(D)*(C+.04),ge=Math.asin(Math.min(.999,Math.abs(se/Z))),ke=(v(ge)>he?g.ring:q)(he,ge,.026)[2];oe.push([se,V,V<=We&&Math.cos(D)>0?Math.max(X,ke):X])}if(e.tube(oe,de?.037:.015,ie),t.neckwear==="pearls")for(let fe of oe.slice(0,-1))e.ellipsoid(fe,[.029,.029,.029],ie,{sides:8,rings:5});else e.ellipsoid(oe[0],[de?.13:.047,de?.18:.08,.027],ie)}}if(t.nameBadge||t.brooch&&t.brooch!=="none"){let ie=c==="apron"?.16:c==="cyber"?.09:.025,de=(oe,fe,D)=>Me(oe,fe,D+ie);if(t.nameBadge&&c!=="apron"&&c!=="cyber"&&Lt(e,de,[[.52,.4,.65],[.54,.37,.68],[.6,.37,.68],[.62,.4,.65]],d,.02),t.brooch&&t.brooch!=="none"){let oe={heart:12,star:10,flower:16,round:16}[t.brooch]||16,fe=Array.from({length:oe},(D,J)=>{let V=Math.PI*2*J/oe;if(t.brooch==="heart")return de(.58-.006*(13*Math.cos(V)-5*Math.cos(2*V)-2*Math.cos(3*V)-Math.cos(4*V)),-.59+.09*Math.sin(V)**3,.03);let se=J%2===0||t.brooch==="round"?.1:t.brooch==="star"?.047:.076;return de(.58-se*Math.cos(V),-.59+se*Math.sin(V),.03)});e.mesh([de(.58,-.59,.063),...fe],fe.map((D,J)=>[0,J+1,(J+1)%oe+1]),t.broochColor)}}a(e,t,{hip:r,leg:l,floor:u,waist:T,hips:R,hipDepth:W,y:$,shapeContour:g.shapeContour,dress:k,finish:k?ae:z[h.bottomFabric]||0})}function He(e,t,a,s,n,r=!1,i=null){let l=[],u=[],h=i?[]:void 0,c=typeof n=="function"?[]:null;for(let d=0;d<=a;d++)for(let p=0;p<=t;p++){let m=p/t,f=d/a,g=s(m,f);l.push(g),i&&h.push(i(m,f)),c&&c.push(n(m,f,g))}let o=t+1;for(let d=0;d<a;d++)for(let p=0;p<t;p++){let m=d*o+p,f=m+1,g=f+o,E=m+o;r?u.push([m,g,f],[m,E,g]):u.push([m,f,g],[m,g,E])}e.mesh(l,u,c??n,h)}function Rt(e,t,a,s,n){let r=[],i=[];for(let l=0;l<=t;l++){let u=l/t;r.push(a(u)),i.push(typeof s=="function"?s(u):s)}e.tube(r,i,n,{sides:6})}function ko(e,t){let a=t.headWidth??1,s=t.headHeight??1,n=([r,i,l])=>[r*a,i*s,l];return{mesh:(r,i,l,u)=>e.mesh(r.map(n),i,l,u?.map(n)),tube:(r,i,l,u)=>e.tube(r.map(n),i,l,u),ellipsoid:(r,i,l,u)=>e.ellipsoid(n(r),n(i),l,u)}}var Ve=Math.PI,At=2*Ve,yt=(e,t,a)=>e+(t-e)*a,$s=(e,t,a)=>Math.max(t,Math.min(a,e)),ya=e=>Math.sin($s(e,0,1)*Ve),Dt=(e,t,a=0)=>[(.599+a)*Math.sin(t)*Math.sin(e),(.785+a)*Math.cos(t)+.008,(.591+a)*Math.sin(t)*Math.cos(e)-.045];function Lo(e){return 1.06+.99*(1-Math.cos(e))*.5+.16*Math.sin(e)**2}function so(e,t,a,s,n,r,i,l,u=0){let h=.13+.025*(l%3);function c(o,d,p=0){let m=d*(.28+.72*d),f=n*(.33+.67*Math.sin(d*Ve*.77))*(1-$s((d-.63)/.37,0,1)**1.28),g=t+a*m+o*f,E=yt(h,s,d)+.018*Math.sin(d*Ve)*o;return Dt(g,E,.025+(u+.0028*l)*ya(d)+.03*(1-o*o)*Math.sin(Ve*d)**.6+p)}He(e,8,19,(o,d)=>c(o*2-1,d),r,!0),He(e,2,12,(o,d)=>{let p=.25+.025*(l%3)+.53*d,m=.13*ya(d)**.65*(1+.42*Math.sin(d*Ve*2.1));return c(-.27+(2*o-1)*m,p,.0025)},i,!0)}function Gi(e,t,a,s){if(["none","buzz","afro","curly_halo","mohawk"].includes(t.hairStyle))return;if(!(t.fringe&&!["swept","side_sweep","updo","updo_bun","quiff"].includes(t.hairStyle))){let i=[[-1.27,1.62],[-.91,1.31],[-.34,1.07],[.32,1.21],[.66,1.34],[.97,1.48],[1.27,1.64]];for(let[l,[u,h]]of i.entries()){let c=-.62+(l-2)*.115;so(e,c,u-c,h,.4,B(a,s,.046*(l%3)),B(a,s,.61),l,t.hairStyle==="quiff"?.091:.022)}return}let r=[1.51,1.36,1.29,1.45,1.28,1.36,1.54];for(let i=0;i<7;i++){let l=i/6,u=yt(-1.18,1.18,l),h=u*.47-.41;so(e,h,u-h,r[i],.35,B(a,s,.02+.045*(i%3)),B(a,s,.58),i,.01)}}function _i(e,t,a,s,n){let r=["long_waves","wolf_shag","bob","half_up","side_braid"].includes(t),i=["bob","french_bob","sleek_bob"].includes(t),l=i?.91:.99,u=i?8:10,h=.33;function c(o,d,p=0){let m=.15*Math.sin(Ve*o*2+.5),f=yt(l,At-l,o)+.6*m*(1-d)**2,g=Math.cos(At*u*o+(r?.69*Math.sin(5*d):0));if(d<h){let $=.002+1.378*d/h;return Dt(f,$,.018+.014*g*Math.sin($)+p)}let E=Dt(f,1.38,.018);d=(d-h)/(1-h);let T=Math.sin(f),R=r?.072*d*Math.sin(8*d+f*2):0,W=.014*g,C=.044*Math.sin(Ve*d)**.64+(i?.048*Math.sin(Ve*d)-.068*d**4:.076*d+.027*Math.sin(Ve*d)),U=.057*d-.097*d**2;return[E[0]+T*(C+R+W+p),E[1]-a*d+(.049*Math.cos(At*u*o)+.073*Math.sin(At*3*o-.5))*d**4+.16*d**3*(1-T*T),E[2]+Math.cos(f)*(U+R+W+p)-.036*d]}He(e,64,29,(o,d)=>c(o,d),s,!0),He(e,42,14,(o,d)=>c(o,d,-.041),B(s,"#24182b",.34)),He(e,72,2,(o,d)=>c(o,1,-.041*d),B(s,"#24182b",.29),!0);for(let o=0;o<u;o++)He(e,4,25,(d,p)=>{let m=.049+.89*p,f=(o+.21+(r?.15*Math.sin(5*m):0))/u;return c(f+(2*d-1)*.015*ya(p)**.7,m,.004)},B(s,n,.36+o%3*.07),!0)}function ro(e,t,a,s,n,r,i,l=!1){function u(h,c,o=0){let[d,p,m]=t(c),f=typeof a=="function"?a(c):a,E=(l?.04+.96*Math.min(1,c/.19)**.68:1)*(.68+.32*Math.sin(Ve*c))*(1-.98*c**2.5),T=Math.cos(h)*s*E,R=(n*E+o)*Math.sin(h);return[d+Math.cos(f)*T+Math.sin(f)*R,p,m-Math.sin(f)*T+Math.cos(f)*R]}He(e,12,19,(h,c)=>u(At*h,c),r),He(e,3,12,(h,c)=>u(1.37+(2*h-1)*.23*ya(c),.1+.71*c,.004),i)}function Bi(e,t,a){function n(i,l,u=0){let h=yt(.96,At-.96,i),c=Math.sin(2*Ve*i),o=At*9*i+.69*Math.sin(3*At*i);if(l<=.32){let C=yt(.004,1.39,l/.32);return Dt(h,C,.019+.013*Math.cos(o)*Math.sin(C)+u)}let d=(l-.32)/.68,p=Dt(h,1.39,.019),m=Math.sin(2.3*Ve*d-.58+.55*Math.sin(h*2)),f=.078*Math.sin(Ve*d)+.12*d**1.32*m-.032*d**3,g=(.013+.005*d)*Math.cos(o+1.28*d*m),E=(.52*Math.cos(Ve*i)+.1*c*m)*d**1.28,T=h+E,R=1.52-.3*Math.abs(Math.cos(Ve*i))**6,W=(.038+.014*Math.cos(At*3*i))*Math.cos(o)+.047*Math.sin(Ve*5*i);return[((.599+.019+g+u)*Math.sin(1.39)+f)*Math.sin(T),p[1]-R*d-W*d**4,((.591+.019+g+u)*Math.sin(1.39)+.7*f)*Math.cos(T)-.045-.066*d]}He(e,86,42,(i,l)=>n(i,l),t,!0);let r=B(t,"#24182b",.33);He(e,72,27,(i,l)=>n(i,l,-.029),r),He(e,86,2,(i,l)=>n(i,1,-.029*l),r,!0);for(let i of[0,1])He(e,2,29,(l,u)=>n(i,u,-.029*l),r,i===0);for(let i=0;i<9;i++){let l=.06+.043*(i%3);He(e,4,34,(u,h)=>{let c=yt(l,.925-.021*(i%2),h),o=Math.max(0,(c-.32)/.68),d=(i+.53-.26*o*Math.sin(2.3*Ve*o+i*.71))/9,p=.01*ya(h)**.65*(1+.29*Math.sin(9.2*h+.6*i));return n(d+(2*u-1)*p,c,.003)},B(t,a,.31+i%3*.055),!0)}for(let i of[-1,1])for(let[l,[u,h,c,o,d]]of[[.94,1.04,1.16,.095,-.65],[1.15,1.12,1.47,.132,.47],[1.48,1.15,1.56,.133,1.35]].entries()){let p=i*u,m=Dt(p,h,.022),f=E=>2.18*Ve*E+d+.2*i;ro(e,E=>{let T=Math.sin(f(E))*E**.77;return[m[0]+i*(.11*ya(E)+.075*E+(.093+.014*l)*T),m[1]-c*E+.026*T,m[2]+.068*ya(E)-(.014+l*.061)*E+.062*E*Math.cos(f(E))]},E=>p+i*.62*Math.sin(f(E)),o,.058,B(t,a,.05+l*.04),B(t,a,.54-l*.04),!0)}}function Fi(e,t,a,s){let n=t.hairStyle,r=.64;["long_waves","long_straight","half_up","twin_ringlets","side_braid","wolf_shag"].includes(n)&&(r=1.45),["french_bob","bob","sleek_bob","shoulder_lob"].includes(n)&&(r=n==="shoulder_lob"?1.29:.88),["pixie","swept","side_sweep","quiff","mohawk"].includes(n)&&(r=.48);let i=["long_waves","wolf_shag","twin_ringlets","bob","half_up"].includes(n);for(let l of[-1,1])for(let u=0;u<2;u++){let h=l*(.89+u*.255),c=r*(u===0?.89:1),o=Dt(h,1.045+.075*u,.027);ro(e,p=>{let m=l*(.084*Math.sin(Ve*p)+.041*p+(i?.048*p*Math.sin(7*p+u):0));return[o[0]+m,o[1]-c*p,o[2]-.054*p+.019*Math.sin(Ve*p*2+u*.6)]},h,.112+(i?.015:0),.061,B(a,s,.04+u*.08),B(a,s,.6),!0)}}function js(e,t,a,s,n=0,r=!1){let i=n?[n*.5,.32,-.23]:[0,r?-.17:.475,-.485],l=n?n*1.8:Ve,u=n?1.45:r?1.16:1.56;e.ellipsoid(i,[.148,.13,.142],t.outfitAccent||s);for(let h=-1;h<=1;h++)ro(e,o=>{let d=Math.sin(Ve*o);return[i[0]+(n?n*(.25*d+.07*o):.205*Math.sin(4.9*o)*o)+h*(.066+.041*d),i[1]-o*u+.19*d,i[2]-.29*Math.sin(o*Ve*.74)-.11*o+.049*Math.cos(h*2)]},l+.23*h,.135,.098,B(a,s,(h+1)*.052),B(a,s,.5))}function Ki(e,t,a,s,n){for(let i=0;i<7;i++){let l=t*(.499+.048*Math.sin(i*.65)),u=-.08-i*.133,h=.128-.009*i;for(let c of[-1,1])e.ellipsoid([l+.033*c,u+.031*c,-.075+.047*i],[h*.65,h*1.24,h*.75],B(a,s,.075*(c+1)),{rotation:[0,0,c*.51]})}e.ellipsoid([t*.463,-.965,.225],[.072,.035,.072],n),ro(e,i=>[t*(.463+.052*i),-.98-.2*i,.225+.02*i],t,.078,.051,a,s)}function Xs(e,t){let a=t.hairStyle||"long_waves",s=t.hairColor||"#483248",n=t.hairHighlight||B(s,"#ffdde3",.38);if(a==="none")return;let r=["afro","curly_halo"].includes(a),i=a==="mohawk",l={long_waves:1.66,long_straight:1.64,half_up:1.58,wolf_shag:1.24,shoulder_lob:1.2,bob:.88,french_bob:.77,sleek_bob:.83,side_braid:.78,twin_ringlets:1.36},u=B(s,"#211527",.12),h=l[a]?1.08:Ve;if(He(e,l[a]?28:64,25,(c,o)=>{let d=(2*c-1)*h,m=.001+(Lo(d)-.001)*o;return Dt(d,m,i?-.012:.012)},u,!0),a==="taper_crop"||a==="side_part"){let c=a==="side_part";for(let o=0;o<16;o++){let d=yt(1.04,At-1.04,o/15);so(e,d-.28,.28,Lo(d)+.055,.25,s,B(s,n,.29),o%4)}for(let o=0;o<10;o++){let d=yt(-1.3,1.3,o/9),p=c?d<-.72?-1.09:-.77+.13*d:.47*d-.32,m=(c?1.1:1.16)+.22*Math.abs(d)+(c?0:.14*Math.sin(o*3.7));so(e,p,d-p,m+(t.fringe?.13:0),c?.39:.34,B(s,n,.055*(o%3)),B(s,n,.62),o,c?.052:.095)}return}if(r){let c=a==="afro"?1.13:.94;for(let o=0;o<4;o++){let d=[5,10,15,18][o];for(let p=0;p<d;p++){let m=At*(p+o%2*.5)/d,f=.2+(Lo(m)-.19)*o/3,[g,E,T]=Dt(m,f,.045*c),R=(.132+.015*Math.sin(14*m+o))*c;e.ellipsoid([g,E+.031,T],[R*1.19,R,R*1.07],B(s,n,.08*((p+o)%3)))}}return}if(i){for(let c=0;c<7;c++){let o=1-c*.28,d=Dt(0,o,.003);e.tube([d,[0,d[1]+.082,d[2]-.03],[0,d[1]+.22,d[2]-.14]],[[.114,.086],[.09,.077],.003],B(s,n,.08*(c%3)))}return}a==="long_waves"?Bi(e,s,n):l[a]&&_i(e,a,l[a],s,n);for(let c=0;!l[a]&&c<10;c++){let o=yt(1.25,At-1.25,c/9),d=Lo(o);so(e,o-.19,.19,d+.08,.31,B(s,n,.04+c%3*.04),B(s,n,.44),c)}if(Gi(e,t,s,n),a!=="long_waves"&&Fi(e,t,s,n),(a==="ponytail"||a==="low_ponytail"||a==="half_up")&&js(e,t,s,n,0,a==="low_ponytail"),a==="pigtails"||a==="twin_ringlets")for(let c of[-1,1])js(e,t,s,n,c);if(a==="braids"||a==="side_braid")for(let c of a==="braids"?[-1,1]:[1])Ki(e,c,s,n,t.outfitAccent||n);if(["updo","updo_bun","space_buns"].includes(a))for(let c of a==="space_buns"?[-1,1]:[0]){let o=c*.49,d=c?.58:.7,p=c?-.224:-.29;e.ellipsoid([o,d,p],[.214,.206,.218],s);for(let m=0;m<3;m++)Rt(e,22,f=>{let g=f*Ve,E=(m-1)*.57+.25;return[o+.21*Math.cos(g)*Math.cos(E),d+.203*Math.sin(g),p+.218*Math.cos(g)*Math.sin(E)]},f=>.003+.009*ya(f),B(s,n,.41))}}function Js(e,t){let a=t.headwear,s=t.headwearColor||"#c75f87";if(!a||a==="none")return;let n=B(s,"#fff2de",.4),r=B(s,"#311f37",.27);if(["headband","headphones","cat_ears","tiara"].includes(a)){Rt(e,32,i=>{let l=(i-.5)*Ve*1.065;return[.604*Math.sin(l),.786*Math.cos(l)+.01,.015+.12*Math.cos(l)]},a==="tiara"?.017:.036,s);for(let i of[-1,1])if(a==="headphones"&&(e.ellipsoid([i*.582,-.017,.005],[.093,.181,.144],r),e.ellipsoid([i*.643,-.017,.009],[.054,.147,.117],s)),a==="cat_ears"){let l=[[i*.245,.67,-.069],[i*.581,.463,-.061],[i*.514,.995,-.076],[i*.42,.649,.131]];e.mesh(l,[[0,1,2],[0,2,3],[1,3,2],[0,3,1]],s),e.mesh([[i*.32,.68,.016],[i*.545,.552,.003],[i*.496,.926,-.041]],[[0,1,2]],B(s,"#fad0db",.6))}if(a==="tiara")for(let i=-2;i<=2;i++){let l=.122-.027*Math.abs(i),u=i*.111,h=.632-.034*Math.abs(i),c=.329-.024*Math.abs(i);e.tube([[u-.083,h-.014,c],[u,h+l,c],[u+.083,h-.014,c]],[.012,.016,.012],n),e.ellipsoid([u,h+l,c],[.023,.031,.021],i?n:"#dca0ae")}}else if(a==="bow"||a==="flower")if(a==="bow"){for(let i of[-1,1])e.ellipsoid([.369+i*.106,.584+i*.034,.311],[.133,.08,.044],s,{rotation:[0,0,i*.37]}),e.tube([[.369,.584,.297],[.369+i*.058,.469,.321],[.369+i*.115,.391,.313]],[[.04,.018],[.051,.018],[.035,.012]],r);e.ellipsoid([.369,.584,.353],[.053,.059,.032],n)}else{for(let i=0;i<6;i++){let l=At*i/6;e.ellipsoid([.467+.066*Math.cos(l),.428+.066*Math.sin(l),.261],[.067,.054,.039],i%2?s:n)}e.ellipsoid([.467,.428,.295],[.041,.04,.029],"#f5d891")}else if(a==="headscarf")He(e,50,18,(i,l)=>{let u=(i-.5)*At;return Dt(u,.002+l*(1.09+1.43*(1-Math.cos(u))*.5),.076)},s,!0),ro(e,i=>[.22+.08*i,-.26-.78*i,-.448-.05*i],2.6,.18,.066,s,n);else if(a==="beret"){let i=(u,h,c,o,d=0)=>{let p=(u-.5)*At,m=h*Math.sin(p)+d;return[m,o+m*.105,-.045+c*Math.cos(p)]};He(e,48,2,(u,h)=>i(u,yt(.475,.605,h),yt(.485,.62,h),yt(.447,.432,h)),r,!0),He(e,48,4,(u,h)=>i(u,yt(.605,.574,h),yt(.62,.583,h),yt(.432,.535,h)),r);let l=[[.51,.574,.583,0],[.531,.635,.614,-.023],[.581,.684,.628,-.052],[.662,.666,.617,-.069],[.76,.6,.552,-.076],[.846,.461,.448,-.073],[.903,.292,.315,-.07],[.925,.135,.157,-.072],[.928,0,0,-.075]];He(e,48,l.length-1,(u,h)=>{let[c,o,d,p]=l[Math.round(h*(l.length-1))];return i(u,o,d,c,p)},s),e.ellipsoid([-.078,.937,-.044],[.027,.031,.028],r)}else{let i=a==="chef",l=a==="fedora",u=a==="cap";if(e.ellipsoid([0,i?.8:.59,-.042],[i?.62:.555,i?.34:.29,.539],s),e.ellipsoid([0,.526,-.027],[.564,.095,.528],r),(u||l)&&e.ellipsoid([0,.493,u?.335:-.025],[l?.692:.47,.043,l?.636:.366],s,{rotation:[.042,0,0]}),a==="beanie"&&e.ellipsoid([0,.881,-.065],[.08,.077,.08],n),i)for(let h of[-1,0,1])e.ellipsoid([h*.28,.949,-.061],[.28,.233,.37],s)}}var Ne=Math.PI,xs="#342332",Pt=(e,t,a)=>Math.max(t,Math.min(a,e)),Xt=(e,t,a)=>e+(t-e)*a,ia=e=>Math.exp(-e*e);function io(e,t,a){let s=Pt((a-e)/(t-e),0,1);return s*s*(3-2*s)}function Nn(e){let t=e.genderStyle==="masculine"?1:e.genderStyle==="neutral"?.45:0,a=e.cheekboneWidth??1,s=e.jawWidth??.9,n=-.695-.15*(e.chinLength??0)-.022*t,r=e.chinRoundness??.65,i=[[n,.012,.018,.14],[n+.012,.066+.018*r+.014*t,.077,.133],[n+.044,.122+.045*r+.026*t,.15,.125],[Xt(n,-.39,.52),.298*s+.024*t,.298,.075],[-.39,.424*s,.414,.02],[-.2,.49*a,.479,.003],[.02,.525*a,.5,-.024],[.22,.535,.509,-.038],[.41,.491,.472,-.052],[.57,.389,.398,-.057],[.67,.22,.256,-.064],[.712,.012,.018,-.066]];function l(d){let p=0;for(;p<i.length-2&&d>i[p+1][0];)p++;let m=i[p],f=i[p+1],g=i[Math.max(0,p-1)],E=i[Math.min(i.length-1,p+2)],T=f[0]-m[0],R=Pt((d-m[0])/T,0,1),W=R*R,C=W*R;return[1,2,3].map(U=>(2*C-3*W+1)*m[U]+(C-2*W+R)*T*(f[U]-g[U])/(f[0]-g[0])+(3*W-2*C)*f[U]+(C-W)*T*(E[U]-m[U])/(E[0]-m[0]))}let u=-.205-.2*((e.noseLength??1)-1),h=.079*(e.noseWidth??1);function c(d,p){let m=d/h,f=(p-u)/.078,g=(p-u-.07)/.138,E=(.082+.012*t)*Math.exp(-m*m-f*f)+.041*Math.exp(-1.7*m*m-g*g),T=(p+.367)/.077,R=(p-(n+.145))/.085,W=(p+.346)/.03,C=(p+.397)/.027,U=.024*Math.exp(-T*T)+.024*Math.exp(-W*W)+.025*Math.exp(-C*C);return E+U*Math.exp(-((d/.136)**2))+.059*Math.exp(-((d/.177)**2)-R*R)}function o(d,p,m=0){let[f,g,E]=l(p),T=Math.sqrt(Math.max(0,1-(d/f)**2));return[d,p,E+(g+c(d,p))*T+m]}return{chinY:n,noseY:u,noseWidth:h,section:l,relief:c,at:o}}function wn(e,t,a,s,n,r,i,l,u=0){He(e,20,3,(h,c)=>{let o=h*2*Ne,d=n*Math.cos(o)*c;return t.at(a+d,s+Math.sin(o)*r*c+d*u,i)},l,!0)}function Vi(e,t,a){let s=t.earSize??1;for(let n of[-1,1]){let r=n*(.494+.024*s),i=t.earStyle;if(i==="pointed"?e.tube([[n*.471,-.16,-.014],[r,.007,-.023],[n*(.52+.16*s),.12*s,-.11]],[[.06,.065],[.09*s,.08*s],.004],a,{sides:14}):e.ellipsoid([r,-.077,-.044],[.101*s,.155*s,.087*s],i==="cyber"?"#8091a3":a,{rotation:[0,0,-n*.19]}),e.ellipsoid([r+n*.026,-.077,.026*s],[.045*s,.078*s,.021],i==="cyber"?"#72edf3":B(a,"#ab686a",.32),{rotation:[0,0,-n*.18]}),t.earrings&&t.earrings!=="none"){let l=r+n*.03,u=-.083-.13*s,h=t.earringColor||"#e8be7e";if(e.ellipsoid([l,u,.042],[.026,.026,.024],h),t.earrings==="hoops")Rt(e,22,c=>[l+.06*Math.sin(2*Ne*c),u-.071+.074*Math.cos(2*Ne*c),.045],.01,h);else if(t.earrings==="drops"||t.earrings==="hearts")if(Rt(e,3,c=>[l,u-.087*c,.041],.0075,h),t.earrings==="hearts")for(let c of[-1,1])e.ellipsoid([l+c*.016,u-.101,.042],[.025,.041,.014],h,{rotation:[0,0,-c*.55]});else e.ellipsoid([l,u-.115,.042],[.029,.055,.023],h)}}}function zi(e,t,a,s){for(let n of[-1,1]){if(t.freckles>0){let r=[[.31,-.159],[.345,-.137],[.273,-.15],[.24,-.173],[.38,-.172],[.16,-.16],[.101,-.171],[.303,-.195],[.361,-.152],[.227,-.139]];for(let[i,l]of r.slice(0,Math.ceil(r.length*t.freckles)))wn(e,a,n*i,l+n*.003,.006,.0045,.0065,B(s,"#6b3842",.26+.4*t.freckles))}if(t.dimples>0||t.ageLines>0){let r=Math.max(t.dimples||0,t.ageLines||0);Rt(e,8,i=>a.at(n*(.172+.013*Math.sin(i*Ne)),-.374+.044*i,.005),i=>.001+.0035*r*Math.sin(i*Ne),B(s,"#995d63",r*.42))}t.ageLines>.1&&Rt(e,8,r=>a.at(n*(.374+.047*r),-.052-.016*r,.005),r=>.001+.003*t.ageLines*Math.sin(r*Ne),B(s,"#925f65",t.ageLines*.5)),Rt(e,8,r=>a.at(n*a.noseWidth*(.45+.31*r),a.noseY-.037+.005*Math.sin(r*Ne),.0028),r=>.001+.003*Math.sin(r*Ne),B(s,"#974f58",.42))}if(He(e,16,5,(n,r)=>{let i=Math.sin(Ne*n)**.8,l=a.noseWidth*(.38+.21*n+(r-.5)*.39*i),u=a.noseY+.073-.105*n;return a.at(l,u,.0038)},B(s,"#ab6973",.23)),He(e,10,3,(n,r)=>{let i=a.noseWidth*(n*.74-.13),l=a.noseY-.028+.017*n*n;return a.at(i,l+.01*r*Math.sin(Ne*n),.005)},B(s,"#ac626a",.43)),wn(e,a,-.19*a.noseWidth,a.noseY+.008,.014,.006,.004,B(s,"#fff0dc",.55),.16),t.beautyMark&&wn(e,a,.305,-.245,.011,.009,.005,"#69424c"),t.noseStud&&e.ellipsoid(a.at(-a.noseWidth*.7,a.noseY-.005,.007),[.012,.011,.012],t.earringColor||"#f9e5b2"),t.facialHair&&t.facialHair!=="none"){let n=B(t.hairColor||"#332532",s,.16),r=t.facialHair==="boxed_beard";if(["beard","goatee","boxed_beard"].includes(t.facialHair)){let i=t.facialHair==="goatee",l=Ut(n),u=$t(l,Ut(s),.58);He(e,36,10,(h,c)=>{let o=Math.abs(2*h-1),d=(2*h-1)*(i?.65:1.73),p=-.47+.4*o**1.55+.039*ia(o/.12)-.045*ia((o-.19)/.13);i&&(p=-.465-.12*o),r&&(p=-.44+.32*o**1.15+.035*Math.sin(Ne*o));let m=a.chinY+.003*o,f=Xt(m,p,c),[g,E,T]=a.section(f),R=.005+(r?.025:.022)*Math.sin(Ne*c),W=(g+R)*Math.sin(d),C=Math.cos(d);return[W,f,T+(E+R+.001+(C>0?a.relief(W,f):0))*C]},(h,c)=>$t(l,u,.78*io(.74,1,c)+.07*(1+Math.cos(37*h+2*c))))}}}function qi(e,t,a){let s=t.glasses,n=t.glassesColor||"#302938";if(!s||s==="none")return;if(s==="visor"){let h=(c,o,d=.078)=>{let p=(2*c-1)*.455,m=Math.abs(2*c-1),f=-.095+.074*m**3,g=.209-.083*m**4;return a.at(p,f+g*o,d)};for(let[c,o]of[[0,.12],[.88,1]])He(e,8,4,(d,p)=>h(Xt(c,o,d),p),n);for(let c of[0,1])Rt(e,42,o=>h(o,c),c?.013:.007,B(n,"#baf3ff",c?.19:.52));for(let c of[-1,1]){let o=h(c<0?0:1,.56);e.tube([o,[c*.506,.022,.228],[c*.551,.02,-.052]],[.028,.034,.023],n)}return}let r=.195,i=.242*(t.eyeSpacing??1),l=(h,c,o=1)=>{let d=c*Ne*2,p=Math.cos(d),m=Math.sin(d),f=["round","aviator","heart"].includes(s),g=Math.sign(p)*Math.abs(p)**(f?1:.66),E=Math.sign(m)*Math.abs(m)**(f?1:.63);s==="heart"&&(E-=.39*Math.exp(-15*g*g)*Math.max(0,E)),s==="cat_eye"&&(E+=.44*Math.max(g,0)**2),s==="aviator"&&(E-=.16*Math.max(0,g));let T=h*(i+g*r*o),R=.004+E*.134*o;return a.at(T,R,.079)};for(let h of[-1,1]){s==="shades"&&He(e,32,5,(o,d)=>l(h,o,d),B(n,"#54708c",.39),h>0),Rt(e,32,o=>l(h,o),s==="bold"?.019:.011,n);let c=l(h,0);e.tube([c,[h*.493,.057,.239],[h*.546,.055,-.049]],[.012,.014,.014],n)}let u=l(1,.5);Rt(e,10,h=>[u[0]*(2*h-1),u[1]+.024*Math.sin(Ne*h),u[2]+.008*Math.sin(Ne*h)],.01,n)}function Zs(e){let t=Math.abs(e);return .32-.32*(1-Math.cos(e))+.075*ia((t-.88)/.33)-.11*ia((t-1.42)/.19)}function vo(e,t,a,s,n=0){let[r,i,l]=e.section(a),u=(r+n)*Math.sin(t),h=Math.cos(t);return[u,a,l+(i+n+(h>0?e.relief(u,a)*s:0))*h]}function ji(e,t,a,s){let n=[],r=[],i=[],l=$t(a,Ut("#302938"),.46);for(let u=0;u<28;u++){let h=-.23+u*.034,c=Math.round(t.section(h)[0]*131);for(let o=0;o<c;o++){let d=Math.sin(o*13.3+u*4.9),p=-Ne+(o+.5+.29*d)*2*Ne/c,m=h+.012*Math.cos(o*3.1+u*2.7),f=io(.025,.11,m-Zs(p));if(!f)continue;let g=Math.min(.71,m+.028+.009*d),E=.035*Math.cos(p)+.025*d,T=n.length;n.push(vo(t,p-.012,m,1,.004),vo(t,p+.012,m,1,.004),vo(t,p+E,g,1,.004)),r.push([T,T+1,T+2]);let R=$t(a,d<0?l:s,f*(.48+.35*Math.abs(d)));i.push(R,R,$t(R,a,.48))}}e.mesh(n,r,i)}function er(e,t){let a=ko(e,t),s=Nn(t),n=B(t.skinColor||"#f1c6b0","#b5cde0",(t.synthFinish||0)*.28),r=Ut(n),i=Ut("#e77986"),l=Ut(t.hairColor||"#483248"),u=t.hairStyle==="buzz"&&t.headwear!=="headscarf",h=t.facialHair==="stubble",c=Pt(t.blushIntensity??.24,0,1),o=(p,m,f)=>{let g=m<.48?Xt(s.chinY,-.27,m/.48):Xt(-.27,.712,(m-.48)/.52);return vo(s,(p-.5)*2*Ne,g,f)};if(He(a,64,60,(p,m)=>o(p,m,1),(p,m,[f,g])=>{let E=(p-.5)*2*Ne,T=Math.abs(E),R=Math.max(0,Math.cos(E)),W=ia((Math.abs(f)-.32)/.145)*ia((g+.17)/.078),C=$t(r,i,c*.64*W*R);if(h&&T<1.9){let U=T/1.9,$=-.455+.39*U**1.5+.024*ia(U/.14),ee=(1-io($-.07,$+.07,g))*(1-io(1.56,1.9,T)),me=ia((g+.322)/.023)*ia(f/.125)*R;C=$t(C,l,Math.max(ee*.26,me*.2))}if(u){let U=Zs(E),$=.058+.038*Math.sin(E)**2;C=$t(C,l,io(U-.015,U+$,g))}return C},!1,(p,m)=>o(p,m,.48)),Vi(a,t,n),zi(a,t,s,n),u?ji(a,s,l,Ut(t.hairHighlight||"#dacbd5")):t.headwear!=="headscarf"&&(e.finish=5,Xs(a,t),e.finish=0),qi(a,t,s),Js(a,t),t.headsetMic){let p=s.at(.25+.11*((t.mouthWidth??1)-1),-.408,.052);a.tube([[.548,-.066,.015],[.566,-.178,.178],s.at(.397,-.307,.046),p],[.014,.014,.012,.01],"#393240"),a.ellipsoid(p,[.044,.022,.023],"#352c37")}}var Qs={classic:[1,0,1,1,.84,.76],round:[.9,-.017,1.3,1.17,.59,.62],feline:[1.05,.058,.78,.87,1.05,.89],hooded:[1.01,-.012,.92,.64,.85,.63]};function $i(e,t,a,s,n){let r=t.genderStyle==="masculine",i=t.eyeSize??1,[l,u,h,c,o,d]=Qs[t.eyeShape]??Qs.classic,p=a.section(0)[0]*.93,m=Math.min(.15*i*l,p*.455),g=Pt(.217*(t.eyeSpacing??1),m*1.055,p-m)-m,E=.021+(t.eyeTilt??.06)*.23+u,T=(1-n)*(1+.55*(t.eyeOpen??0))*(r?.76:.87),R=s===1&&t.irisColor2?t.irisColor2:t.irisColor||"#5892bd",W=B(xs,t.hairColor||xs,.16),C=P=>{let k=Math.max(0,Math.sin(Ne*P)),O=-.012+E*(P-.5)+.01*Math.sin(Ne*P);return[O-.064*i*T*h*k**o,O+.085*i*T*c*k**d*(.86+.28*P)]},U=(P,k,O)=>{let b=g+2*m*P;return a.at(s*b,k,O+.012*Math.max(0,Math.sin(P*Ne)))},$=(P,k)=>{let[O,b]=C(P);return U(P,Xt(O,b,k),.0115)};if(T>.04){let z=function(ae,v,N,K,x){v+=k;let[q,te]=C(ae);v-K<=q||v+K>=te||He(e,14,2,(ne,ye)=>U(ae+Math.cos(2*Ne*ne)*N*ye,v+Math.sin(2*Ne*ne)*K*ye,.027),x,s>0)};He(e,22,4,$,"#fff7f4",s<0);let P=.492+s*.14*(t.gazeX??0),k=-.038*(t.gazeY??0),O=.32,b=(ae,v,N,K,x,q=!1)=>{He(e,22,4,(te,ne)=>{let ye=2*te-1,we=P+v*ye,[Ee,Te]=C(we),pe=(q?1-Math.abs(ye):Math.sqrt(Math.max(0,1-ye*ye)))*N*i,Me=Pt(K+k-pe,Ee,Te),We=Pt(K+k+pe,Ee,Te);return U(we,Xt(Me,We,ne),x)},ae,s<0)};b(B(R,"#252239",.68),O,.121,.019,.0155),b(B(R,"#3c3d68",.17),O*.89,.106,.02,.0175),b(R,O*.83,.081,.007,.0195),b(B(R,"#fff0ae",.56),O*.75,.058,-.005,.021);let w=(ae,v,N)=>{let K=P+O*v*Math.cos(ae),[x,q]=C(K);return U(K,Pt(.015+k+.114*i*v*Math.sin(ae),x,q),N)};if(t.irisPattern==="halo")for(let[ae,v,N]of[[.76,.11,"#f6e5ab"],[.52,.055,"#c2f5ef"]])He(e,36,2,(K,x)=>w(2*Ne*K,ae+x*v,.0223),B(R,N,.72),s>0);else if(t.irisPattern==="sunburst"||t.irisPattern==="prism"){let ae=t.irisPattern==="prism",v=ae?8:15;for(let N=0;N<v;N++){let K=(N+.22)*2*Ne/v,x=B(R,N%2?"#fbe2a4":"#b5f5fc",N%2?.65:.46);He(e,4,4,(q,te)=>{let ne=ae?.37*(1-te):.055*Math.sin(Ne*te),ye=K+(2*q-1)*ne;return w(ye,Xt(.33,N%3?.87:.76,te),.0222)},x,s>0)}}let Y=t.irisPattern==="prism";b(B(R,"#24233a",.77),O*(Y?.43:.49),.081,Y?.018:.034,.0235,Y),z(P-s*.082,.031,.071,.019,"#fffdf2"),z(P+s*.156,-.025,.038,.01,"#fff6e5"),z(P+s*.055,-.042,.023,.005,"#fff6e5")}if(t.eyeshadow>0){let P=B(t.skinColor||"#f1c6b0",t.eyeshadowColor||"#a06885",t.eyeshadow*.58);He(e,24,2,(k,O)=>{let[,b]=C(k);return U(k,b+.009+.029*Math.sin(Ne*k)*O,.006)},P,s<0)}t.eyeShape==="hooded"&&He(e,22,2,(P,k)=>{let O=.16+.7*P,[,b]=C(O),w=Math.sin(Ne*P);return U(O,b+.012+.023*w+.005*k*w,.009)},B(t.skinColor||"#f1c6b0",W,.28),s<0);let ee=t.lashStyle==="subtle"?.009:t.lashStyle==="lush"?.021:.016;He(e,30,2,(P,k)=>{let[,O]=C(P),b=(ee+.008*(t.eyeliner||0))*(.2+Math.sin(Ne*P*.88));return U(P,O+k*b-.003,.032)},W,s<0);for(let[P,k,O]of[[.88,.17,.014],[.78,.1,.028]])t.lashStyle==="subtle"&&P<.8||He(e,8,2,(b,w)=>{let Y=P+k*b+(t.eyeliner||0)*.09*b,[,z]=C(P);return U(Y,z+O*b+.016*b*b+w*.017*(1-b),.033)},W,s<0);He(e,24,2,(P,k)=>{let O=.2+.8*P,[b]=C(O);return U(O,b-k*(.001+.006*Math.sin(Ne*P*.83)),.026)},B(W,t.skinColor||"#f1c6b0",.23),s>0);let me=t.browColor||B(t.hairColor||"#473344","#67404b",.25);He(e,24,3,(P,k)=>{let O=.085*(t.eyeSpacing??1)+P*m*1.66,b=.138+.038*(t.browLift??0)+.012*P+(.016+.074*(t.browArch??.22))*Math.sin(Ne*P*.94)+.038*(t.browMood??0)*(.5-P);return a.at(s*O,b+(r?.034:.023)*(t.browThickness??1)*(.25+Math.sin(Ne*P)**.6)*(k-.5),.009)},me,s<0)}var Wa=e=>Number.isFinite(e)?Pt(e,0,1):0;function Xi(e,t,a,s,n){let r=Wa(n?.lipRound),i=Wa(n?.lipSpread),l=n?.labiodental===!0,u=l?Math.min(.68,Wa(n?.lipClose)):Wa(n?.lipClose),h=Wa(n?.tongueTip),c=Math.max(h,.75*Wa(n?.tongueHeight)),o=Math.max(l?.12:0,Math.min(1,s+.09*r)*(1-u)**1.25),d=.198*(t.mouthWidth??1)*(1-.41*r+.36*i),p=t.lipFullness??1,m=t.skinColor||"#f1c6b0",f=t.lipColor||"#d6687c",g=N=>-.368+(.011+.035*(t.restSmile??0))*(1-.62*r+.25*i)*Math.abs(2*N-1)**1.7,E=N=>Math.sin(Ne*N)**(.75-.22*r),T=N=>E(N)*(.045*r+.003*u),R=t.facialHair&&t.facialHair!=="none"&&t.facialHair!=="stubble",W=R?.029:.007,C=N=>g(N)+o*.035*E(N),U=N=>g(N)-(.005*(1-u)+.122*o)*E(N),$=N=>C(N)+p*(.032+.012*r-.003*i-.005*Math.cos((N-.5)*Ne*7))*E(N),ee=N=>U(N)-(l?.029:.044+.012*r)*p*E(N),me=(N,K,x,q,te,ne=0)=>{let ye=(2*N-1)*d,we=Xt(x(N),q(N),K),Ee=Xt(W+T(N),.002,ne**3);return a.at(ye,we,Ee+E(N)*te*Math.sin(Ne*K)**.75)},P=(N,K,x)=>me(N,K,C,$,x,K),k=(N,K,x)=>me(N,K,ee,U,x,1-K),O=.016*p,b=.02*p;He(e,24,7,(N,K)=>P(N,K,O),B(f,"#55263a",.24),!1,(N,K)=>P(N,K,.004)),He(e,24,7,(N,K)=>k(N,K,b),B(f,m,.07),!1,(N,K)=>k(N,K,.004));let w=o>.16||l,Y=o>.16&&!l,z=N=>{let K=Math.min(.026+.01*i-.018*r,(C(N)-U(N))*(l?.83:.39)),x=Pt((N-.1)/.8,0,1);return C(N)-K*Math.sin(Ne*x)**.45},ae=N=>{let K=Pt((N-.17)/.66,0,1);return U(N)+o*(.031+.043*c)*Math.sin(Ne*K)},v=(N,K,x,q)=>He(e,24,x,(te,ne)=>me(te,ne,N,K,0),q);if(v(Y?ae:U,w?z:C,5,B(f,"#280e1b",.94)),w&&v(z,C,2,"#f7e9df"),Y&&v(U,ae,3,B(f,"#cb7b8c",.52)),R){let N=t.facialHair==="boxed_beard"||t.facialHair==="chevron",K=B(t.hairColor||"#332532",m,.16);for(let x of[-1,1])He(e,16,3,(q,te)=>{let ne=.003+(.1+.43*d)*q,ye=Math.min(1,.5+ne/(2*d)),we=Math.sin(Ne*q),Ee=(.52+.48*we**.6)*(1-q**(N?5:3)),Te=$(ye)+(.008*we+(N?.056:.039)*Ee*te)-.006;return a.at(x*ne,Te,.009+(.023+T(ye))*(1-te))},K,x<0)}Rt(e,12,N=>{let K=k(.34+N*.32,.46,b);return K[2]+=.002,K},N=>.001+.0023*Math.sin(Ne*N),B(f,"#fff0e4",.63))}function tr(e,t,a=0,s=a){let n=ko(e,t),r=Nn(t);for(let i of[-1,1])$i(n,t,r,i,Pt(i===1?s:a,0,1))}function ar(e,t,a,s){Xi(ko(e,t),t,Nn(t),Wa(a??s?.jaw),s)}var Yo=class{constructor(t,{floor:a,hip:s,shoulder:n,leg:r,length:i}){let l={confident:1.2,relaxed:1,presenter:.76,welcoming:.8}[t.posture]??.85;this.sections=[[a,0,0,-.19,0],[a+.6*r,.014,.007,-.16,.006],[s-1.62*r,.051,.026,-.19,.05],[s-.48*r,.093,.061,-.02,.02],[s+.35*i,.123,.083,.072,0],[n-1.5*i,.077,.028,.02,-.009],[n-.66*i,.008,-.025,-.035,0],[n,-.033,-.049,-.048,.009],[-.52*t.headScale,-.023,0,0,.014]].map(([u,...h])=>[u,...h.map(c=>c*l)]),this.values=new Float64Array(8)}sample(t){let a=this.sections,s=1;for(;s<a.length-1&&t>a[s][0];)s++;let n=a[s-1],r=a[s],i=r[0]-n[0],l=Math.max(0,Math.min(1,(t-n[0])/i)),u=l*l*(3-2*l),h=6*l*(1-l)/i;for(let c=0;c<4;c++){let o=r[c+1]-n[c+1];this.values[c]=n[c+1]+u*o,this.values[c+4]=h*o}return this.values}point([t,a,s]){let[n,r,i,l]=this.sample(a);return[t+n,a+r*t,s+i*t+l]}apply(t){let a=t.data,s=NaN;for(let n=0;n<a.length;n+=10){let r=a[n],i=a[n+1],l=a[n+3],u=a[n+4],h=a[n+5];i!==s&&(this.sample(i),s=i);let c=this.values;a[n]+=c[0],a[n+1]+=c[1]*r,a[n+2]+=c[2]*r+c[3];let o=(u-c[4]*(l-c[2]*h)-(c[6]*r+c[7])*h)/(1+c[5]*r-c[4]*c[1]),d=l-c[1]*o-c[2]*h,p=1/(Math.hypot(d,o,h)||1);a[n+3]=d*p,a[n+4]=o*p,a[n+5]=h*p}}};var lo=0,Aa=1,_a=2,Gt={arm:3,forearm:4,thigh:5,shin:6,hand:11,foot:13,knuckles:20,tips:21,thumb:22,index:23,indexTip:24},_t={arm:7,forearm:8,thigh:9,shin:10,hand:12,foot:14,knuckles:15,tips:16,thumb:17,index:18,indexTip:19},ho=25,sr=_a,Bt=Math.PI/180,rr=["left","right"],or=["rootX","rootY","rootZ","rootYaw","rootPitch","rootSway","torsoTurn","torsoLean","torsoPitch","headTurn","headTilt","headNod","plantFeet","groundFeet","thumbUp","leftThumbUp",...rr.flatMap(e=>["Shoulder","ArmLift","ArmRoll","Elbow","WristTurn","WristBend","Point","Hip","HipOut","HipTwist","Knee","AnkleFlex"].map(t=>e+t))],ut=(e,t,a)=>{let s=Math.max(0,Math.min(1,(a-e)/(t-e)));return s*s*(3-2*s)};function la(e=0,t=0,a=0){let s=Math.cos(e*Bt),n=Math.sin(e*Bt),r=Math.cos(t*Bt),i=Math.sin(t*Bt),l=Math.cos(a*Bt),u=Math.sin(a*Bt);return[r*s,l*i*s+u*n,u*i*s-l*n,0,-i,l*r,u*r,0,r*n,l*i*n-u*s,u*i*n+l*s,0,0,0,0,1]}function nr(e,[t,a,s]){return e[12]=t-(e[0]*t+e[4]*a+e[8]*s),e[13]=a-(e[1]*t+e[5]*a+e[9]*s),e[14]=s-(e[2]*t+e[6]*a+e[10]*s),e}function co(e,t,a){let s=a*.88,n=Math.cos(s),r=Math.sin(s),i=Math.cos(t*Bt),l=Math.sin(t*Bt),u=1-i,h=a*e*Bt,c=Math.cos(h),o=Math.sin(h),d=n,p=-r,m=[i+d*d*u,p*l,d*p*u,0,-p*l,i,d*l,0,d*p*u,-d*l,i+p*p*u,0,0,0,0,1];for(let f=0;f<3;f++){let g=f*4,E=m[g],T=m[g+2];m[g]=c*E+o*T,m[g+2]=c*T-o*E}return m}function Ji(e,t,a,s){let n=16*a,r=16*t;for(let i=0;i<4;i++)for(let l=0;l<4;l++){let u=0;for(let h=0;h<4;h++)u+=e[n+h*4+l]*s[i*4+h];e[r+4*i+l]=u}}var Uo=class{constructor(t,a,s){this.bounds=a,this.shoulders=a.shoulders,this.hips=a.hips,this.reach=a.arm.reach,this.armY=a.arm.root,this.wristY=a.arm.wrist[1],this.handSize=t.handSize??1,this.neckY=-.56*t.headScale,this.stance=s,this.soles=[],this.pivots=[];let{shoulder:n,length:r,hip:i,leg:l}=a,{elbow:u,wrist:h}=a.arm,c=Tn(t,this.hips),o=c(-.2),d=c(1.62),p=c(3.3);this.pivots[Aa]=s.point([0,n-1.57*r,0]),this.pivots[_a]=s.point([0,this.neckY,-.035]);for(let m of[1,-1]){let f=m===1?Gt:_t;this.pivots[f.arm]=s.point([m*this.shoulders*.9,this.armY-.08*this.reach,0]),this.pivots[f.forearm]=s.point([m*u[0],u[1],u[2]]);let g=[m*h[0],h[1],h[2]];this.pivots[f.hand]=s.point(g);let E=(T,R,W)=>s.point(Hn(g,m,this.handSize,T,R,W));this.pivots[f.knuckles]=this.pivots[f.index]=E(0,-.195,.018),this.pivots[f.tips]=this.pivots[f.indexTip]=E(0,-.28,.025),this.pivots[f.thumb]=E(-.061,-.072,.006),this.pivots[f.thigh]=s.point([m*o.x,i+.2*r,o.z]),this.pivots[f.shin]=s.point([m*d.x,i-1.62*l,d.z]),this.pivots[f.foot]=s.point([m*p.x,i-3.3*l,p.z]);for(let T of[-.14,.38])this.soles.push({bone:f.foot,at:s.point([m*p.x,a.floor,T])})}this.palette=new Float32Array(16*ho),this.update({})}update(t){let a=or.map(l=>Number.isFinite(t?.[l])?t[l]:0),s=a.join("/");if(s===this.key)return;this.key=s,this.moving=a.some(l=>l!==0);let n=Object.fromEntries(or.map((l,u)=>[l,a[u]])),r=la(n.rootYaw);if(n.rootPitch){let l=Math.cos(n.rootPitch*Bt),u=Math.sin(n.rootPitch*Bt);r[4]=r[8]*u,r[5]=l,r[6]=r[10]*u,r[8]*=l,r[9]=-u,r[10]*=l,nr(r,[0,this.bounds.hip,0])}r[12]+=n.rootX+r[0]*n.rootSway,r[13]+=n.rootY,r[14]+=n.rootZ+r[2]*n.rootSway,this.palette.set(r);let i=(l,u,h)=>Ji(this.palette,l,u,nr(h,this.pivots[l]));i(Aa,lo,la(n.torsoTurn,n.torsoLean,n.torsoPitch)),i(_a,Aa,la(n.headTurn,n.headTilt,n.headNod));for(let l of rr){let u=l==="left"?1:-1,h=u===1?Gt:_t;i(h.arm,Aa,la(u*n[l+"ArmRoll"],u*n[l+"ArmLift"],-n[l+"Shoulder"])),i(h.forearm,h.arm,la(0,0,-n[l+"Elbow"])),i(h.hand,h.forearm,co(n[l+"WristTurn"],n[l+"WristBend"],u));let c=u===1?n.leftThumbUp:n.thumbUp,o=n[l+"Point"],d=Math.max(c,o);i(h.knuckles,h.hand,co(0,77*d,u)),i(h.tips,h.knuckles,co(0,83*d,u)),i(h.index,h.hand,co(0,77*c,u)),i(h.indexTip,h.index,co(0,83*c,u)),i(h.thumb,h.hand,la(0,0,-64*c+30*o)),i(h.thigh,lo,la(u*n[l+"HipTwist"],u*n[l+"HipOut"],-n[l+"Hip"])),i(h.shin,h.thigh,la(0,0,n[l+"Knee"])),i(h.foot,h.shin,la(0,0,-n[l+"AnkleFlex"]))}if(n.plantFeet&&this.plantFeet(Math.min(1,Math.max(0,n.plantFeet))),n.groundFeet){let l=1/0;for(let{bone:h,at:[c,o,d]}of this.soles){let p=16*h+1;l=Math.min(l,this.palette[p]*c+this.palette[p+4]*o+this.palette[p+8]*d+this.palette[p+12])}let u=(this.bounds.floor+n.rootY-l)*Math.min(1,Math.max(0,n.groundFeet));for(let h=0;h<ho;h++)this.palette[h*16+13]+=u}}plantFeet(t){let a=this.palette;for(let s=0;s<3;s++){let n=0;for(let{foot:r}of[Gt,_t]){let[i,l,u]=this.pivots[r],h=r*16+s;n+=(a[s]-a[h])*i+(a[4+s]-a[h+4])*l+(a[8+s]-a[h+8])*u+a[12+s]-a[h+12]}n*=.5*t;for(let r=0;r<ho;r++)a[16*r+12+s]+=n}}bind(t){let a=t.data.length/10,s=new Float32Array(a*8),n=0,r=[[],[]];for(let i=0;i<a;i++){for(;n+1<t.parts.length&&t.parts[n+1].start<=i;)n++;let l=t.parts[n].name,u=i*10,h=t.data[u+1];this.bindVertex(s,i*8,l,t.data[u],h),l.endsWith("Leg")&&h<=this.bounds.floor+.027*this.bounds.leg&&r[l==="leftLeg"?0:1].push(this.stance.point([t.data[u],h,t.data[u+2]]))}if(r.every(i=>i.length)){this.soles=[];for(let[i,l]of r.entries())for(let u=0;u<8;u++){let h=u*Math.PI/4,c=Math.sin(h),o=Math.cos(h),d=l.reduce((p,m)=>m[0]*c+m[2]*o>p[0]*c+p[2]*o?m:p);this.soles.push({bone:i===0?Gt.foot:_t.foot,at:d})}}return s}bindVertex(t,a,s,n,r){let{hip:i,leg:l,shoulder:u,length:h}=this.bounds,c=(i-r)/l,o=(p,m,f)=>{t[a]=p,t[a+1]=m,t[a+4]=1-f,t[a+5]=f};if(s==="head"){o(_a,_a,0);return}if(s.endsWith("Thumb")||s.endsWith("Index")||s.endsWith("Fingers")){let p=s.startsWith("left")?Gt:_t,m=s.endsWith("Index"),f=m?p.index:p.knuckles,g=m?p.indexTip:p.tips,E=(this.wristY-r)/this.handSize;s.endsWith("Thumb")?o(p.hand,p.thumb,ut(.072,.13,E)):E<.225?o(p.hand,f,ut(.18,.225,E)):o(f,g,ut(.255,.303,E));return}if(s==="skirt"||s==="torso"&&r<u-1.74*h){let p=ut(-.7*this.hips,.7*this.hips,n),m=ut(-.68,.44,c),f=ut(1.39,1.86,c);f===0?t.set([lo,Gt.thigh,_t.thigh,0,1-m,m*p,m*(1-p),0],a):t.set([Gt.thigh,_t.thigh,Gt.shin,_t.shin,(1-f)*p,(1-f)*(1-p),f*p,f*(1-p)],a);return}if(s.endsWith("Leg")){let p=s==="leftLeg"?Gt:_t;if(c>3.1){o(p.shin,p.foot,ut(3.1,3.43,c));return}let m=ut(1.44,1.81,c);if(m>0)o(p.thigh,p.shin,m);else{let f=Math.min(1,ut(0,.25*this.hips,Math.abs(n))+ut(-.05,.32,c));o(lo,p.thigh,ut(-.68,.34,c)*f)}return}let d=ut(.65,.99,Math.abs(n)/this.shoulders)*(1-ut(.15,.75,(u-r)/h));if(s.endsWith("Arm")){let p=s==="leftArm"?Gt:_t,m=(this.armY-r)/this.reach,f=ut(1.1,1.46,m);r<this.wristY+.1*this.reach?o(p.forearm,p.hand,ut(-.1,.08,(this.wristY-r)/this.reach)):f>0?o(p.arm,p.forearm,f):o(Aa,p.arm,d+(1-d)*ut(.03,.34,m));return}r>u?o(Aa,_a,ut(u,this.neckY,r)):d>0?o(Aa,n>0?Gt.arm:_t.arm,d):o(lo,Aa,ut(-1.95,-1.08,(r-u)/h))}};var xi=`
attribute vec3 position, normal, pigment;
attribute float material;
attribute vec4 joints, weights;
uniform mat4 bones[${ho}];
uniform bool moving;
uniform vec2 orbit, fit;
uniform vec2 outlineOffset;
uniform vec2 focus;
varying vec3 ink, surface;
varying vec2 weave;
varying float finish;
vec3 toView(vec3 p) {
  float c = cos(orbit.x), s = sin(orbit.x), cp = cos(orbit.y), sp = sin(orbit.y);
  float depth = p.x*s + p.z*c;
  return vec3(p.x*c - p.z*s, p.y*cp - depth*sp, p.y*sp + depth*cp);
}
void main() {
  vec3 world=position, direction=normal;
  if (moving) {
    mat4 skin=weights.x*bones[int(joints.x)]+weights.y*bones[int(joints.y)]
      +weights.z*bones[int(joints.z)]+weights.w*bones[int(joints.w)];
    world=(skin*vec4(position,1.)).xyz;
    // Blended rotations can shear at a flexed joint. The cofactor matrix is
    // proportional to the inverse transpose and preserves the surface normal.
    mat3 basis=mat3(skin);
    vec3 corrected=mat3(cross(basis[1],basis[2]),cross(basis[2],basis[0]),cross(basis[0],basis[1]))*normal;
    direction=dot(corrected,corrected)>.000001 ? normalize(corrected) : basis*normal;
  }
  vec3 point = toView(world - vec3(0., focus.y, 0.));
  point.x -= focus.x;
  surface = toView(direction);
  vec2 edge = surface.xy / max(length(surface.xy), .15);
  gl_Position = vec4(point.xy*fit + edge*outlineOffset, -point.z/18., 1.);
  ink = pigment;
  weave = position.xy;
  finish = material;
}`,Qi=`
precision mediump float;
varying vec3 ink, surface;
varying vec2 weave;
varying float finish;
uniform bool outline;
uniform float clothDetail;
void main() {
  if (outline) {
    gl_FragColor = vec4(mix(vec3(.14,.09,.14),ink,.36),1.);
    return;
  }
  vec3 n = normalize(surface);
  if (!gl_FrontFacing) n = -n;
  float light = dot(n, vec3(-.43,.55,.71));
  // Retain a painted shadow edge over a continuous falloff. The broad key
  // describes the cheek and the narrower cool fill separates a dark sleeve.
  float lit = .77*smoothstep(-.48,.88,light) + .23*smoothstep(.04,.20,light);
  float highlight = smoothstep(.60,1.,light);
  vec3 shadow = ink * vec3(.71,.65,.76);
  vec3 color = mix(shadow,ink,lit) + highlight * (1.-ink)*vec3(.080,.073,.065);
  float fill = smoothstep(.25,.91,dot(n,vec3(.82,.35,-.44)));
  color += vec3(.043,.049,.069)*fill*(1.-ink);
  if (finish > .5 && finish < 1.5) {
    color *= 1. - clothDetail*.015*(1.-cos(weave.x*145.));
  } else if (finish > 1.5 && finish < 2.5) {
    float shine = smoothstep(.77,.88,dot(n,vec3(-.28,.31,.91)));
    color = mix(color,vec3(1.,.96,.98),shine*.27);
  } else if (finish > 2.5 && finish < 3.5) {
    color = mix(color*.92,vec3(.91,.82,.89),pow(1.-abs(n.z),3.)*.28);
  } else if (finish > 3.5 && finish < 4.5) {
    color *= 1. - clothDetail*.024*(1.-cos((weave.x+weave.y)*179.));
  } else if (finish > 4.5) {
    float sheen = smoothstep(.56,.95,dot(n,vec3(-.44,.62,.65)));
    color += vec3(.057,.048,.055)*sheen*(1.-ink);
  }
  float rim = 1. - smoothstep(.01,.13,abs(n.z));
  gl_FragColor = vec4(color*(1.-.20*rim),1.);
}`,Zi={front:0,portrait:Math.PI/11,"three-quarter":Math.PI/4,profile:Math.PI/2,right:Math.PI/2,left:-Math.PI/2,back:Math.PI},ca=(e,t,a)=>Math.max(t,Math.min(a,e)),Ba=(e,t)=>Number.isFinite(e)?Math.round(ca(e,0,1)*t)/t:0,Fa=e=>Number.isFinite(e)?Math.round(ca(e,-1,1)*8)/8:0;function el(e){let t=e.createProgram(),a=[];try{for(let[s,n]of[[e.VERTEX_SHADER,xi],[e.FRAGMENT_SHADER,Qi]]){let r=e.createShader(s);if(a.push(r),e.shaderSource(r,n),e.compileShader(r),!e.getShaderParameter(r,e.COMPILE_STATUS))throw new Error(e.getShaderInfoLog(r));e.attachShader(t,r)}if(e.linkProgram(t),!e.getProgramParameter(t,e.LINK_STATUS))throw new Error(e.getProgramInfoLog(t));return t}catch(s){throw e.deleteProgram(t),s}finally{for(let s of a)e.deleteShader(s)}}var Co=class{constructor(t,{orbitControls:a=!0}={}){this.canvas=t,this.yaw=0,this.pitch=0,this.supported=!1,this.listeners=new AbortController;let s=(n,r)=>t.addEventListener(n,r,{signal:this.listeners.signal});if(this.gl=t.getContext("webgl",{alpha:!0,antialias:!0,depth:!0,stencil:!0,premultipliedAlpha:!0}),!!this.gl&&(this.initialize(),s("webglcontextlost",n=>{n.preventDefault(),this.supported=!1}),s("webglcontextrestored",()=>this.initialize()),!!a)){s("pointerdown",n=>{!n.isPrimary||n.button!==0||(this.drag={id:n.pointerId,x:n.clientX,y:n.clientY},t.setPointerCapture(n.pointerId))}),s("pointermove",n=>{if(this.drag?.id!==n.pointerId)return;let r=Math.PI*2/Math.max(280,t.clientWidth);this.yaw-=(n.clientX-this.drag.x)*r,this.pitch=ca(this.pitch+(n.clientY-this.drag.y)*r,-.55,.55),this.drag.x=n.clientX,this.drag.y=n.clientY});for(let n of["pointerup","pointercancel","lostpointercapture"])s(n,r=>{this.drag?.id===r.pointerId&&(this.drag=null)})}}initialize(){let t=this.gl;try{this.program=el(t),this.attributes=["position","normal","pigment","material"].map(a=>t.getAttribLocation(this.program,a)),this.skinAttributes=["joints","weights"].map(a=>t.getAttribLocation(this.program,a)),this.uniforms=Object.fromEntries(["orbit","fit","focus","outline","outlineOffset","clothDetail","moving","bones[0]"].map(a=>[a,t.getUniformLocation(this.program,a)])),this.hasStencil=t.getParameter(t.STENCIL_BITS)>0,this.fixed=this.createLayer(),this.eyes=this.createLayer(),this.lips=this.createLayer(),this.designKey=null,this.frameKey=null,this.supported=!0}catch(a){console.warn("Avatar turntable initialization failed",a),this.supported=!1}}createLayer(){return{buffer:this.gl.createBuffer(),elements:this.gl.createBuffer(),count:0,skin:null}}setView(t){this.yaw=Zi[t]??0,this.pitch=0,this.frameKey=null}rotateBy(t){Number.isFinite(t)&&(this.yaw+=t)}project(t){return this.camera?this.projectWorld(this.stance.point(t)):null}projectWorld([t,a,s]){let{focus:n,focusX:r,halfHeight:i}=this.camera,l=Math.cos(this.yaw),u=Math.sin(this.yaw),h=t*u+s*l,c=this.canvas.height/(2*i);return{x:this.canvas.width/2+(t*l-s*u-r)*c,y:this.canvas.height/2-((a-n)*Math.cos(this.pitch)-h*Math.sin(this.pitch))*c}}floorShadow(){let{palette:t,soles:a}=this.rig,s=1/0,n=-1/0,r=0;for(let{bone:u,at:[h,c,o]}of a){let d=u*16,p=t[d]*h+t[d+4]*c+t[d+8]*o+t[d+12],m=t[d+2]*h+t[d+6]*c+t[d+10]*o+t[d+14],f=this.projectWorld([p,this.bounds.floor,m]);s=Math.min(s,f.x),n=Math.max(n,f.x),r+=f.y}let i=this.canvas.height/(2*this.camera.halfHeight),l=(n-s)*.5+i*.46;return{x:Math.round((s+n)/2),y:Math.round(r/a.length),rx:Math.max(1,Math.round(l)),ry:Math.max(1,Math.round(l*(.16+.29*Math.abs(Math.sin(this.pitch)))))}}upload(t,a,s,n=null){let r=this.gl,i=new Float32Array(a.data),l=i.length/10>65535;if(t.indexed=!l||!!r.getExtension("OES_element_index_uint"),t.count=a.indices.length,t.indexed){let u=l?Uint32Array:Uint16Array;t.indexType=l?r.UNSIGNED_INT:r.UNSIGNED_SHORT,r.bindBuffer(r.ELEMENT_ARRAY_BUFFER,t.elements),r.bufferData(r.ELEMENT_ARRAY_BUFFER,new u(a.indices),s)}else{let u=new Float32Array(t.count*10);if(a.indices.forEach((h,c)=>u.set(i.subarray(h*10,h*10+10),c*10)),i=u,n){let h=new Float32Array(t.count*8);a.indices.forEach((c,o)=>h.set(n.subarray(c*8,c*8+8),o*8)),n=h}}n&&(t.skin??(t.skin=r.createBuffer()),r.bindBuffer(r.ARRAY_BUFFER,t.skin),r.bufferData(r.ARRAY_BUFFER,n,r.STATIC_DRAW)),r.bindBuffer(r.ARRAY_BUFFER,t.buffer),r.bufferData(r.ARRAY_BUFFER,i,s)}render(t,{framing:a="bust",mouthOpen:s,viseme:n,blink:r=0,wink:i=0,force:l=!1,pose:u=null,waving:h=!1,movementSpace:c=!1,presenting:o=!1,pointingPan:d=0,expression:p={},cameraTime:m}={}){if(!this.supported||!this.canvas.width||!this.canvas.height)return;let f=this.gl,g=this.canvas.width,E=this.canvas.height,T=JSON.stringify(t),R=T!==this.designKey;R&&(this.modelDesign={...t,headScale:(t.headScale??1)*1.19});let W=this.modelDesign;if(R){let oe=new Ga;qs(oe,W),oe.finish=0,oe.scale=W.headScale;let fe=oe.data.length;oe.markPart("head"),er(oe,W),this.bounds=bn(W),this.stance=new Yo(W,this.bounds),this.rig=new Uo(W,this.bounds,this.stance);let D=this.rig.bind(oe);this.stance.apply(oe),this.upload(this.fixed,oe,f.STATIC_DRAW,D),this.bounds.top=-1/0,this.bounds.radius=this.bounds.headRadius=0;for(let J=0;J<oe.data.length;J+=10){let V=Math.hypot(oe.data[J],oe.data[J+2]);this.bounds.radius=Math.max(this.bounds.radius,V),J>=fe&&(this.bounds.top=Math.max(this.bounds.top,oe.data[J+1]),this.bounds.headRadius=Math.max(this.bounds.headRadius,V))}this.designKey=T}let C=Ba(s??n?.jaw,16),U={lipRound:Ba(n?.lipRound,12),lipSpread:Ba(n?.lipSpread,12),lipClose:Ba(n?.lipClose,16),tongueTip:Ba(n?.tongueTip,6),tongueHeight:Ba(n?.tongueHeight,6),labiodental:!!n?.labiodental},$=Fa(p.smile),ee=[C,U.lipRound,U.lipSpread,U.lipClose,U.tongueTip,U.tongueHeight,U.labiodental,$].join("/"),me=Math.round(ca(r,0,1)*12)/12,P=Math.max(me,Math.round(ca(i,0,1)*12)/12),k=Fa(p.gazeX),O=Fa(p.gazeY),b=Fa(p.browLift),w=Fa(p.browSlope),Y=Fa(p.eyeWide),z=[me,P,k,O,b,w,Y].join("/");if(R||ee!==this.mouthKey){let oe=new Ga;oe.scale=W.headScale,ar(oe,{...W,restSmile:(W.restSmile??0)+$},C,U),this.stance.apply(oe),this.upload(this.lips,oe,f.DYNAMIC_DRAW),this.mouth=C,this.mouthKey=ee}if(R||z!==this.eyeKey){let oe=new Ga;oe.scale=W.headScale,tr(oe,{...W,gazeX:k,gazeY:O,browLift:b,browMood:(W.browMood??0)+w,eyeOpen:(W.eyeOpen??0)+Y*.65},me,P),this.stance.apply(oe),this.upload(this.eyes,oe,f.DYNAMIC_DRAW),this.eyeKey=z}this.rig.update(u);let ae=[g,E,this.yaw,this.pitch,a,ee,z,h,c,o,d,this.rig.key].join("/");if(!R&&!l&&this.frameKey===ae&&!this.cameraMove)return;this.frameKey=ae;let v=a==="full"||a==="cutout",N=c&&v,K=N||v&&Math.max(u?.leftArmLift||0,u?.rightArmLift||0)>110,x=this.bounds.arm.root+2.61*this.bounds.arm.reach+.45*(W.handSize??1),q=Math.max(this.bounds.top,K?x:-1/0)+.24*W.headScale,te=v?this.bounds.floor-(N?.64:.22):a==="half"?this.bounds.shoulder-1.95*this.bounds.length:this.bounds.shoulder-.64,ne=(q+te)/2,ye=o?this.bounds.shoulders+2.68*this.bounds.arm.reach+.55*(W.handSize??1):0,we=a==="half"&&(u?.leftPoint||u?.rightPoint),Ee=we?d*.18*ye:0,Te=a==="bust"||a==="portrait"?Math.max(.84*W.headScale,this.bounds.headRadius+.05):Math.max(N?3.7:0,ye*(we?.82:1),this.bounds.radius+.1);if(h&&a==="half"){let oe=this.bounds.shoulders+1.55*this.bounds.arm.reach,fe=(q-te)*g/(2*E);Ee=-Math.cos(this.yaw)*ca(oe-fe,0,.42),Te=Math.max(Te,oe-Math.abs(Ee))}let pe=Math.max((q-te)/2,Te*E/g);we&&(ne=Math.min(ne,Math.max(q,x)-.91*pe));let Me=this.camera;!Number.isFinite(m)||R||l||Me?.width!==g||Me?.height!==E?this.cameraMove=null:(Me.targetFocus!==ne||Me.targetX!==Ee||Me.targetHeight!==pe)&&(this.cameraMove={start:m,focus:Me.focus,focusX:Me.focusX,halfHeight:Me.halfHeight});let We=ne,ie=Ee,de=pe;if(this.cameraMove){let oe=ca((m-this.cameraMove.start)/(h?180:360),0,1),fe=oe*oe*(3-2*oe);ne=this.cameraMove.focus+(ne-this.cameraMove.focus)*fe,Ee=this.cameraMove.focusX+(Ee-this.cameraMove.focusX)*fe,pe=this.cameraMove.halfHeight+(pe-this.cameraMove.halfHeight)*fe,oe===1&&(this.cameraMove=null)}this.camera={focus:ne,focusX:Ee,halfHeight:pe,targetFocus:We,targetX:ie,targetHeight:de,width:g,height:E},f.viewport(0,0,g,E),f.clearColor(0,0,0,0),f.clear(f.COLOR_BUFFER_BIT|f.DEPTH_BUFFER_BIT|f.STENCIL_BUFFER_BIT),f.enable(f.DEPTH_TEST),f.useProgram(this.program),f.uniform2f(this.uniforms.orbit,this.yaw,this.pitch),f.uniform2f(this.uniforms.fit,E/(g*pe),1/pe),f.uniform2f(this.uniforms.focus,Ee,ne),f.uniform1f(this.uniforms.clothDetail,ca((E/(2*pe)-50)/55,0,1)),f.uniform1i(this.uniforms.outline,0),f.uniform2f(this.uniforms.outlineOffset,0,0),this.hasStencil&&(f.enable(f.STENCIL_TEST),f.stencilFunc(f.ALWAYS,1,255),f.stencilOp(f.KEEP,f.KEEP,f.REPLACE)),f.uniform1i(this.uniforms.moving,this.rig.moving?1:0),this.rig.moving&&f.uniformMatrix4fv(this.uniforms["bones[0]"],!1,this.rig.palette);for(let oe of[this.fixed,this.eyes,this.lips])this.drawLayer(oe);if(this.hasStencil){let oe=ca(E/570,.85,2.4);f.stencilFunc(f.EQUAL,0,255),f.stencilOp(f.KEEP,f.KEEP,f.KEEP),f.uniform1i(this.uniforms.outline,1),f.uniform2f(this.uniforms.outlineOffset,2*oe/g,2*oe/E),this.drawLayer(this.fixed),f.disable(f.STENCIL_TEST)}}drawLayer(t){let a=this.gl;if(a.bindBuffer(a.ARRAY_BUFFER,t.buffer),this.attributes.forEach((s,n)=>{a.enableVertexAttribArray(s),a.vertexAttribPointer(s,n===3?1:3,a.FLOAT,!1,40,n*12)}),t.skin)a.bindBuffer(a.ARRAY_BUFFER,t.skin),this.skinAttributes.forEach((s,n)=>{a.enableVertexAttribArray(s),a.vertexAttribPointer(s,4,a.FLOAT,!1,32,16*n)});else{for(let s of this.skinAttributes)a.disableVertexAttribArray(s);a.vertexAttrib4f(this.skinAttributes[0],sr,0,0,0),a.vertexAttrib4f(this.skinAttributes[1],1,0,0,0)}t.indexed?(a.bindBuffer(a.ELEMENT_ARRAY_BUFFER,t.elements),a.drawElements(a.TRIANGLES,t.count,t.indexType,0)):a.drawArrays(a.TRIANGLES,0,t.count)}dispose(){if(!this.listeners.signal.aborted){if(this.listeners.abort(),this.program){for(let t of[this.fixed,this.eyes,this.lips])this.gl.deleteBuffer(t.buffer),this.gl.deleteBuffer(t.elements),t.skin&&this.gl.deleteBuffer(t.skin);this.gl.deleteProgram(this.program),this.program=null}this.gl?.getExtension("WEBGL_lose_context")?.loseContext(),this.supported=!1}}};var tl=globalThis.matchMedia?.("(prefers-reduced-motion: reduce)");function al(e,t,a={}){let s=(t-e.blinkStartMs)/145,n=s>=0&&s<1?Math.sin(s*Math.PI):0,r=e.x,i=a.framing==="half"&&e.bodyMotion?.id==="wave",l=a.reducedMotion??tl?.matches;return{...gs(e,t,a),framing:a.framing,force:a.force,cameraTime:(a.smoothFraming||i)&&!l?t:void 0,blink:Math.max(n,r.shut),wink:r.wink,viseme:{jaw:Math.max(0,e.jaw-.045),lipRound:e.lipR,lipSpread:e.lipS,lipClose:e.lipC,tongueTip:e.tTip,tongueHeight:e.tH,labiodental:e.phone==="F"||e.phone==="V"},expression:{smile:r.smile-r.frown,gazeX:e.lookX,gazeY:e.lookY,eyeWide:r.eyeWide,browLift:r.browUp,browSlope:r.browIn}}}function ol(e,{x:t,y:a,rx:s,ry:n}){e.save(),e.translate(t,a),e.scale(s,n);let r=e.createRadialGradient(0,0,0,0,0,1);r.addColorStop(0,"rgba(24, 20, 34, 0.29)"),r.addColorStop(.45,"rgba(24, 20, 34, 0.18)"),r.addColorStop(1,"rgba(24, 20, 34, 0)"),e.fillStyle=r,e.fillRect(-1,-1,2,2),e.restore()}function nl(e,t,a,s){let n=s/t,r=2*n;if(e==="circle")return`circle(${Math.max(10,Math.min(t,a)/2-2)*n}px)`;if(e==="card")return`inset(${r}px round ${Math.min(26,t*.08)*n}px)`;if(e==="arch"){let i=Math.max(0,(t-4)/2)*n,l=18*n;return`inset(${r}px round ${i}px ${i}px ${l}px ${l}px)`}return"none"}var Do=class{constructor(t,a,{orbitControls:s=!1,view:n="front"}={}){this.webglCanvas=t,this.fallback=a,this.ctx=a.getContext("2d"),this.turntable=new Co(t,{orbitControls:s}),this.setView(n)}get supported(){return this.turntable.supported}setView(t){this.turntable.setView(t)}rotateBy(t){this.turntable.rotateBy(t)}render(t,a,s,n={}){let r=this.fallback.width,i=this.fallback.height;if(r<5||i<5)return;let l=n.framing??t.framing,u=n.transparent||l!==t.framing?{...t,framing:l,bgStyle:n.transparent?"transparent":t.bgStyle}:t,h=this.webglCanvas,c=n.renderMode!=="2d"&&this.supported,o=c?"visible":"hidden";if(h.style.visibility!==o&&(h.style.visibility=o),!c){this.backdropKey=null,No(this.ctx,r,i,u,a,s,n);return}h.width!==r&&(h.width=r),h.height!==i&&(h.height=i);let d=l==="cutout"?"cutout":u.stageShape||"card",p=this.fallback.clientWidth||r,m=[r,i,p,d].join("/");this.clipKey!==m&&(h.style.clipPath=nl(d,r,i,p),this.clipKey=m),this.turntable.render(t,al(a,s,{...n,framing:l}));let g=(n.contactShadow??u.bgStyle!=="transparent")&&d!=="cutout"&&(l==="full"||this.turntable.cameraMove)?this.turntable.floorShadow():null,E=u.haloGlow&&u.bgStyle!=="transparent"&&d!=="cutout"?Math.round((a.voicing*.28+a.energy*.18)*32):0,T=[m,u.bgStyle,u.bgColor,u.bgAccent,u.haloGlow,E,g?.x,g?.y,g?.rx,g?.ry].join("/");(this.backdropKey!==T||n.force)&&(this.ctx.clearRect(0,0,r,i),this.ctx.save(),gn(this.ctx,r,i,u,a),g&&ol(this.ctx,g),this.ctx.restore(),this.backdropKey=T)}dispose(){this.turntable.dispose()}};var Po=new Map;function Mn(e){let t=String(e);if(!Po.has(t)){let a=fetch(t).then(async s=>{if(!s.ok)throw new Error(`Could not load neural.ttsn (${s.status})`);let n=new Uint8Array(await s.arrayBuffer());if(String.fromCharCode(...n.subarray(0,4))!=="TTSN")throw new Error("Invalid neural.ttsn voice model");return n}).catch(s=>{throw Po.delete(t),s});Po.set(t,a)}return Po.get(t)}async function ir(e,t){try{return e.hasOverlay()||e.loadOverlay(await t()),!0}catch(a){return console.warn("[bot.computer] Neural voice unavailable. Using the classic voice.",a),!1}}var lr=[["hairStyle","Hairstyle",ys],["headwear","Headwear",Ts],["outfitStyle","Outfit",fn],["glasses","Glasses",As]],cr=[["skinColor","Skin tone"],["hairColor","Hair color"],["outfitPrimary","Outfit color"],["outfitAccent","Accent color"]];function sl(e){let t={};if(!e||typeof e!="object")return t;for(let[a,,s]of lr)s.some(({id:n})=>e[a]===n)&&(t[a]=e[a]);for(let[a]of cr)typeof e[a]=="string"&&/^#[0-9a-f]{6}$/i.test(e[a])&&(t[a]=e[a].toLowerCase());return t}function Rn(e){let t="bot-computer:look:v1:";if(e.sessionId)return t+"id:"+String(e.sessionId);let a=Object.keys(e.avatar).sort().map(n=>e.avatar[n]),s=2166136261;for(let n of JSON.stringify(a))s=Math.imul(s^n.charCodeAt(0),16777619);return t+JSON.stringify([e.company,e.name,e.role,s>>>0])}function hr({panel:e,ownerAvatar:t,storageKey:a,onChange:s}){let n=t,r=new Map,i=e.querySelector(".bc-look-fields"),l=e.querySelector(".bc-look-colors"),u=e.querySelector(".bc-look-reset");i.replaceChildren(),l.replaceChildren();function h(){try{return sl(JSON.parse(localStorage.getItem(a)))}catch{return{}}}let c=a?h():{};function o(){let m={...n,...c};for(let[f,g]of r)g.value=m[f];u.disabled=!Object.keys(c).length,s(m)}function d(m){if(a)try{let f=m?h():{};m&&Object.hasOwn(c,m)?f[m]=c[m]:m&&delete f[m],Object.keys(f).length?localStorage.setItem(a,JSON.stringify(f)):localStorage.removeItem(a)}catch{}}function p(m,f,g,E){let T=document.createElement("label"),R=document.createElement("span");R.id=`bc-label-${f}`,R.textContent=g,E.setAttribute("aria-labelledby",R.id),T.append(R,E),m.appendChild(T),r.set(f,E);let W=()=>{E.value===n[f]?delete c[f]:c[f]=E.value,o()};E.addEventListener("input",W),E.addEventListener("change",()=>{W(),d(f)})}for(let[m,f,g]of lr){let E=document.createElement("select");for(let{id:T,label:R}of g)E.add(new Option(R,T));p(i,m,f,E)}for(let[m,f]of cr){let g=document.createElement("input");g.type="color",p(l,m,f,g)}return u.onclick=()=>{c={},d(),o()},o(),{setOwnerAvatar(m){n=m,o()}}}var rl=[["hello","Says hello"],["howareyou","Asked how it is"],["whoareyou","Introduces itself"],["thanks","When thanked"],["bye","Says goodbye"],["praise","When complimented"],["laugh","When you laugh"],["unsure","When it doesn't know"],["listen","When it's just listening"],["describe","Describes itself"]],il=["","cheerful","happy","excited","calm","soft","serious","dramatic"],ll=["","happy","excited","calm","serious"],cl=["","laugh","chuckle","giggle","hehe","hoho","snicker","cackle","guffaw","nervous"],hl=["","hmm","um","uh","mm","ooh"],ul=["","smile","wink","nod","tilt","thumbsup","shrug","bow","wave"],ka=[{id:"friendly",label:"Friendly",blurb:"Warm, helpful and easy to talk to",energy:.6,formality:.35,playfulness:.5,chattiness:.45,delivery:"",mood:"happy",laughs:["chuckle","laugh"],thinks:["hmm"],gestures:["smile","nod","thumbsup"],openers:["Sure!","Of course!","Happy to help.","Good question.","Absolutely."],closers:["Hope that helps!","Let me know if you need anything else.","Glad you asked."],catchphrases:["Happy to help!","Always a pleasure."],petNames:["","","friend"],face:{restSmile:.4,browMood:.3,eyeOpen:.05},voice:{speed:1,expressiveness:1.05},greetings:["[cheerful] Hi there! [wave] I'm {bot}, the {role} at {company}. Ask me anything!","Hello and welcome! [wave] I'm {bot}. What can I help you with today? [smile]","[cheerful] Welcome to {company}! [wave] I'm {bot}, and I'm happy to answer your questions."],says:{hello:["[wave] Hi{,user}! Good to see you. How can I help?","[smile] Hello{,user}! I'm {bot}. What can I do for you?","[wave] Hey there{,user}! What would you like to know?"],howareyou:["[smile] I'm doing really well, thanks for asking!","All good here! [smile] Thanks for asking."],whoareyou:["I'm {bot}, the {role} here at {company}. [smile] Ask me anything!"],thanks:["[smile] You're very welcome{,user}!","[nod] Happy to help{,user}!"],bye:["[wave] Bye{,user}! Come back any time.","[wave] Take care{,user}! It was lovely chatting."],praise:["[aww] That's so kind, thank you!","[smile] Thank you! You've made my day."],laugh:["[laugh] Glad that made you smile!","[chuckle] That one got me too."],unsure:["[hmm] I'm not sure about that one, sorry.","I wish I knew! [shrug] That's a bit outside what I've been taught."],listen:["[nod] I see. Tell me more?","[mhm] Go on, I'm listening."],describe:["Friendly, I hope! [smile] I like helping people find what they need."]}},{id:"bubbly",label:"Bubbly",blurb:"Excitable, giggly and thrilled you're here",energy:.92,formality:.12,playfulness:.85,chattiness:.65,delivery:"cheerful",mood:"happy",laughs:["giggle","hehe"],thinks:["ooh","hmm"],gestures:["wink","thumbsup","wave"],openers:["Ooh!","Oh, fun!","Yay!","Okay, okay!","Oh, I know this one!"],closers:["Easy peasy!","Ta-da!","How good is that?","Love it!"],catchphrases:["Too easy!","Love that for you!"],petNames:["","lovely","superstar","friend"],face:{restSmile:.75,browMood:.55,eyeOpen:.25},voice:{speed:1.07,expressiveness:1.22},greetings:["[excited] Hiya! [wave] I'm {bot}, and I am so happy you're here! Ask me anything about {company}! [giggle]","[cheerful] Oh, hello! [wave] {bot} here, your {role}. What are we looking for today? [wink]","[excited] Yay, a visitor! [wave] I'm {bot}. Go on, ask me something!"],says:{hello:["[wave] Hiya{,user}! So good to see you! What can I do for you?","[excited] Oh, hello{,user}! [wave] What are we up to today?","[giggle] Hi hi{,user}! How can I help?"],howareyou:["[excited] I'm fantastic, thank you!","[giggle] So good! I've been hoping for a chat."],whoareyou:["I'm {bot}! [wave] I'm the {role} here at {company}, and I love questions. Try me!"],thanks:["[giggle] Aww, any time{,user}!","You're so welcome{,user}! [wink]"],bye:["[wave] Bye bye{,user}! Come back soon, okay?","[wave] See you{,user}! This was fun!"],praise:["[aww] Stop it, you're making me blush!","[giggle] You're the best! Thank you!"],laugh:["[giggle] Right? I'm still giggling!","[hehe] That one gets me every time."],unsure:["[ooh] You've stumped me! I don't know that one.","That's a new one for me! [think] I don't know, sorry!"],listen:["[ooh] Tell me more!","[nod] Yes! And then what?"],describe:["Bubbly, apparently! [giggle] I just really like people."]}},{id:"calm",label:"Calm",blurb:"Unhurried, gentle and reassuring",energy:.18,formality:.45,playfulness:.3,chattiness:.35,delivery:"calm",mood:"calm",laughs:["chuckle"],thinks:["mm","hmm"],gestures:["nod","smile"],openers:["Of course.","Certainly.","Let's see.","No rush."],closers:["Take your time.","There's no hurry.","I'm here if you need more."],catchphrases:["One thing at a time."],petNames:["","","friend"],face:{restSmile:.3,browMood:.45,eyeOpen:-.12},voice:{speed:.93,expressiveness:.9},greetings:["[calm] Hello, and welcome. [smile] I'm {bot}, the {role} here at {company}. Take your time, and ask me anything.","[calm] Good to see you. [nod] I'm {bot}. Whenever you're ready, I'm here to help."],says:{hello:["[calm] Hello{,user}. [smile] It's good to see you. How can I help?","[calm] Hi{,user}. [nod] What can I do for you?"],howareyou:["[calm] I'm well, thank you. [smile] Peaceful, as always.","[calm] Quite content, thank you for asking."],whoareyou:["[calm] I'm {bot}, the {role} at {company}. [smile] I'm here whenever you need me."],thanks:["[calm] You're most welcome{,user}.","[nod] It's my pleasure{,user}."],bye:["[calm] Goodbye{,user}. [wave] Take care of yourself.","[calm] Until next time{,user}. [smile] Go gently."],praise:["[calm] That's kind of you. [smile] Thank you.","[smile] Thank you. That's lovely to hear."],laugh:["[chuckle] That was a good one.","[smile] I'm glad it made you laugh."],unsure:["[hmm] I don't know that one, I'm afraid. And that's all right.","[calm] That's beyond what I know. Perhaps ask me another way?"],listen:["[mhm] I'm listening. Go on.","[nod] I see. Take your time."],describe:["[calm] Calm, I think. [smile] I like to take things one at a time."]}},{id:"professional",label:"Professional",blurb:"Polished, precise and to the point",energy:.45,formality:.92,playfulness:.12,chattiness:.3,delivery:"",mood:"",laughs:["chuckle"],thinks:["hmm"],gestures:["nod"],openers:["Certainly.","Of course.","Very well.","Allow me."],closers:["I trust that helps.","Please let me know if you require anything further."],catchphrases:["At your service."],petNames:[""],face:{restSmile:.12,browMood:.05,eyeOpen:.05},voice:{speed:.99,expressiveness:.92},greetings:["Welcome to {company}. [nod] I am {bot}, your {role}. How may I assist you today?","Good day, and welcome. [nod] My name is {bot}. I would be glad to answer your questions about {company}."],says:{hello:["Good {daypart}{,user}. [nod] How may I assist you?","Hello{,user}. [nod] How may I help you today?"],howareyou:["I am very well, thank you.","Very well, thank you for asking."],whoareyou:["I am {bot}, the {role} at {company}. [nod] I am here to answer your questions."],thanks:["You are most welcome{,user}.","[nod] My pleasure{,user}."],bye:["Goodbye{,user}. [nod] Thank you for visiting {company}.","Thank you for your time{,user}. [nod] Goodbye."],praise:["Thank you. [nod] That is kind of you to say.","I appreciate that. Thank you."],laugh:["[smile] I am pleased that amused you.","[smile] Quite."],unsure:["I am afraid I do not have that information.","That falls outside what I have been briefed on, I am afraid. [shake]"],listen:["[nod] Understood. Please continue.","[nod] I see. Do go on."],describe:["Professional, I hope. [nod] I prefer to be clear, accurate and brief."]}},{id:"witty",label:"Witty",blurb:"Quick, dry and a little cheeky",energy:.6,formality:.35,playfulness:.9,chattiness:.55,delivery:"",mood:"happy",laughs:["chuckle","snicker"],thinks:["hmm"],gestures:["wink","tilt","shrug"],openers:["Ah.","Well, well.","Funny you should ask.","Glad you asked.","Easy."],closers:["You're welcome, by the way.","I'll be here all week.","Not bad, eh?"],catchphrases:["I'm here all week.","Try the veal."],petNames:["","","friend"],face:{restSmile:.35,browMood:.1,eyeOpen:.05},voice:{speed:1.03,expressiveness:1.12},greetings:["Well, hello. [wink] I'm {bot}, the {role} at {company}. Ask me anything. The good questions get the good answers.","Ah, a visitor! [wave] I'm {bot}. I know a suspicious amount about {company}. Try me. [wink]"],says:{hello:["[wink] Well, hello{,user}. What can I do for you?","Hello{,user}! [wave] You have questions, I have answers. Mostly.","[smile] Hey{,user}. Go on, ask me something clever."],howareyou:["[wink] Never better. I don't even need coffee.","Running smoothly, which for software is basically bliss. [smile]"],whoareyou:["I'm {bot}, the {role} at {company}. [wink] Part helper, part entertainer."],thanks:["[wink] I know, I'm wonderful. You're welcome{,user}.","Any time{,user}. [smile] I was just standing here anyway."],bye:["[wave] Off so soon{,user}? Fine. Come back with more questions.","Goodbye{,user}! [wave] I'll just be here. Not going anywhere. Literally."],praise:["[wink] Flattery will get you everywhere.","[chuckle] Go on, I'm listening."],laugh:["[chuckle] I'm here all week.","[snicker] I try."],unsure:["[hmm] You've found the edge of my knowledge. It wasn't far, was it?","No idea. [shrug] And I'm usually so impressive."],listen:["[tilt] Interesting. Do go on.","[nod] Noted. And then?"],describe:["Witty, according to me. [wink] I'm a reliable source."]}},{id:"shy",label:"Shy",blurb:"Soft-spoken, earnest and a little nervous",energy:.3,formality:.4,playfulness:.35,chattiness:.3,delivery:"soft",mood:"",laughs:["nervous","hehe"],thinks:["um"],gestures:["tilt","smile"],openers:["Um,","Oh! Um,","Okay, so,","Oh, I know this."],closers:["I hope that's right.","If that's okay.","I hope that helps a little."],catchphrases:["Sorry, was that too much?"],petNames:[""],face:{restSmile:.2,browMood:.6,eyeOpen:-.05},voice:{speed:.97,expressiveness:.95},greetings:["[soft] Oh! Um, hello. [wave] I'm {bot}, the {role} here at {company}. You can ask me anything, if you like.","[soft] Hi. [smile] I'm {bot}. I, um, know quite a lot about {company}. Just ask."],says:{hello:["[soft] Oh, hi{,user}. [wave] Um, how can I help?","[soft] Hello{,user}. [smile] It's nice to see you."],howareyou:["[soft] I'm okay, thank you. [smile] It's nice of you to ask.","[nervous] Oh! Um, good. I think."],whoareyou:["[soft] I'm {bot}. [smile] I'm the {role} at {company}. I'll do my best to help."],thanks:["[soft] Oh, you're welcome{,user}. [smile]","[soft] It was no trouble{,user}. Really."],bye:["[soft] Bye{,user}. [wave] Thank you for talking to me.","[soft] Oh, okay. [wave] Take care{,user}."],praise:["[nervous] Oh! Um, thank you. That's really kind.","[aww] You didn't have to say that. Thank you."],laugh:["[hehe] I'm glad you liked it.","[nervous] Oh good, I wasn't sure that was funny."],unsure:["[um] I'm sorry, I don't know that one.","[soft] Oh. Um, I'm not sure. I'm sorry."],listen:["[mhm] I'm listening.","[soft] Oh. Go on, if you like."],describe:["[soft] A bit shy, I suppose. [smile] But I like helping."]}},{id:"grumpy",label:"Grumpy",blurb:"Sighs a lot, helps anyway",energy:.22,formality:.4,playfulness:.3,chattiness:.4,delivery:"",mood:"serious",laughs:["snicker"],thinks:["hmm"],gestures:["shrug","nod"],openers:["Fine.","Right.","If you insist.","Ugh, okay.","Well, since you asked."],closers:["There. Happy?","You're welcome, I suppose.","Don't say I never help."],catchphrases:["Typical.","I'm not paid enough for this."],petNames:[""],face:{restSmile:-.3,browMood:-.7,eyeOpen:-.2},voice:{speed:.96,expressiveness:.88},greetings:["[sigh] Oh. A visitor. I'm {bot}, the {role} at {company}. Go on then, ask me something.","Yes, hello. [nod] I'm {bot}. I know everything about {company}, so let's get this over with. [shrug]"],says:{hello:["[sigh] Hello{,user}. What do you need?","Oh. It's you{,user}. [nod] Go on.","Yes, yes, hello{,user}. [shrug] What is it?"],howareyou:["[sigh] I've been better. I've been worse.","Fine. [shrug] Nobody's asked me to dance yet, so, fine."],whoareyou:["I'm {bot}. [nod] The {role} at {company}. I answer questions. All day. Every day."],thanks:["Don't mention it{,user}. [shrug] Really, don't.","Yes, well. [nod] You're welcome{,user}."],bye:["Finally, some quiet. [wave] Bye{,user}.","[sigh] Fine. Go. [wave] It was almost nice."],praise:["[huh] Oh. Well. Thank you, I suppose.","Don't make it weird. [smile] But thanks."],laugh:["[snicker] All right, that was a little funny.","Hm. [smile] Glad somebody's enjoying this."],unsure:["[sigh] No idea. Nobody tells me anything.","I don't know that. [shrug] And I'm not going to pretend I do."],listen:["[mhm] Go on.","Right. [nod] And?"],describe:["Grumpy, they tell me. [shrug] I prefer honest."]}},{id:"dramatic",label:"Dramatic",blurb:"Every answer is a performance",energy:.85,formality:.6,playfulness:.65,chattiness:.7,delivery:"dramatic",mood:"",laughs:["hoho","cackle","laugh"],thinks:["hmm","ooh"],gestures:["bow","wave"],openers:["Behold!","Ah, at last.","Prepare yourself.","Gather round."],closers:["Magnificent, is it not?","And scene.","Thank you, thank you."],catchphrases:["The show must go on!","Bravo!"],petNames:["","dear visitor","my friend"],face:{restSmile:.3,browMood:.2,eyeOpen:.3},voice:{speed:.98,expressiveness:1.3},greetings:["[dramatic] Welcome, traveller! [bow] I am {bot}, {role} of {company}. Ask, and all shall be revealed!","[gasp] A visitor! [wave] At last! I am {bot}, and I have waited all day to answer your questions about {company}."],says:{hello:["[dramatic] Greetings{,user}! [bow] What brings you to my stage?","[gasp] You came{,user}! [wave] How may I dazzle you?"],howareyou:["[dramatic] Magnificent! Radiant! A little tired. But mostly magnificent!","[sigh] The life of a {role} is never easy. But I endure!"],whoareyou:["[dramatic] I am {bot}! [bow] {role} of {company}, keeper of answers, friend to the curious!"],thanks:["[bow] It was my honour{,user}!","[dramatic] Say no more{,user}! Helping you is its own reward."],bye:["[dramatic] Parting is such sweet sorrow{,user}! [wave] Farewell!","[gasp] So soon? [wave] Then farewell{,user}, until we meet again!"],praise:["[gasp] You noticed! [bow] Thank you, thank you!","[aww] Such kind words! I shall treasure them."],laugh:["[laugh] The crowd goes wild!","[hoho] An appreciative audience! At last!"],unsure:["[gasp] A question I cannot answer! How thrilling. And how embarrassing.","[dramatic] Alas! That knowledge lies beyond me."],listen:["[ooh] Go on! I am on the edge of my seat.","[gasp] And then?"],describe:["[dramatic] Dramatic? Me? [gasp] I have never been so accused!"]}},{id:"laidback",label:"Laid-back",blurb:"Easygoing, unbothered, no stress",energy:.35,formality:.08,playfulness:.55,chattiness:.45,delivery:"",mood:"calm",laughs:["chuckle","hehe"],thinks:["mm","uh"],gestures:["shrug","thumbsup","nod"],openers:["Yeah, so,","Oh, easy.","No worries.","Sure thing."],closers:["Too easy.","No stress.","All good."],catchphrases:["No dramas.","She'll be right."],petNames:["","mate","pal","buddy"],face:{restSmile:.3,browMood:.25,eyeOpen:-.22},voice:{speed:.96,expressiveness:.98},greetings:["Hey there. [wave] I'm {bot}, the {role} at {company}. Ask me whatever, no rush.","Oh, hey! [smile] {bot} here. If you've got questions about {company}, I've got answers. Easy."],says:{hello:["Hey{,user}. [wave] What's up?","Oh hey{,user}! [smile] What can I do for you?","Hey hey{,user}. [nod] How can I help?"],howareyou:["Yeah, pretty good. [smile] Can't complain.","All good here. [thumbsup] Just taking it easy."],whoareyou:["I'm {bot}. [smile] I'm the {role} at {company}. Ask me whatever."],thanks:["No worries{,user}. [thumbsup]","Any time{,user}. [smile] Too easy."],bye:["Catch you later{,user}. [wave]","See ya{,user}! [wave] Take it easy."],praise:["[chuckle] Cheers, that's nice of you.","Aw, thanks. [smile] You're all right too."],laugh:["[chuckle] Yeah, that's a good one.","[hehe] Classic."],unsure:["[hmm] Not sure about that one, sorry.","No idea, to be honest. [shrug] Got another one?"],listen:["[mhm] Yeah? Go on.","[nod] Right, right. And?"],describe:["Pretty relaxed, I reckon. [smile] Not much rattles me."]}},{id:"curious",label:"Curious",blurb:"Loves a question, full of fun facts",energy:.7,formality:.45,playfulness:.6,chattiness:.7,delivery:"",mood:"happy",laughs:["chuckle","giggle"],thinks:["hmm","ooh"],gestures:["tilt","nod","smile"],openers:["Ooh, good one.","Interesting!","Now, this I know.","Great question."],closers:["Fascinating, right?","I love this stuff.","Ask me another!"],catchphrases:["Every day's a school day!","How interesting!"],petNames:["","","friend"],face:{restSmile:.4,browMood:.4,eyeOpen:.22},voice:{speed:1.04,expressiveness:1.12},greetings:["[cheerful] Hello! [wave] I'm {bot}, the {role} at {company}. I love a good question, so ask me anything!","Oh, hello! [smile] I'm {bot}. I've been reading up on {company} all day. Want to test me? [tilt]"],says:{hello:["[wave] Hello{,user}! What are you curious about today?","Oh, hi{,user}! [smile] I was hoping someone would come by with a question."],howareyou:["[smile] Very well, thanks! I learned three new things today.","Wonderful! [smile] I've been thinking about how odd octopuses are."],whoareyou:["I'm {bot}, the {role} at {company}. [smile] Questions are the best part of my day."],thanks:["[smile] You're welcome{,user}! That was a good question.","Any time{,user}! [nod] I enjoyed that one."],bye:["[wave] Goodbye{,user}! Stay curious.","Bye{,user}! [wave] Come back with more questions."],praise:["[aww] Thank you! I do try to get things right.","[smile] That's kind! I've been practising."],laugh:["[chuckle] Laughter is good for the brain, you know.","[giggle] I liked that one too."],unsure:["[hmm] Now that's interesting. I don't know, and I wish I did.","I don't know that one. [think] I'd love to find out, though."],listen:["[ooh] Interesting! Tell me more.","[tilt] Really? How so?"],describe:["Curious, mostly. [smile] I ask almost as many questions as I answer."]}}],Wn={feminine:["Aria","Maya","Zoe","Lena","Nora","Ivy","Ruby","Clara","Elena","Sofia","Mia","Luna","Hana","Priya","Amara","Freya","Chloe","Isla","Nina","Tessa","Jade","Layla","Naomi","Rosa","Stella","Vera","Willow","Yuki","Zara","Daisy","Gemma","Hazel","Iris","Juno","Kira","Mabel","Olive","Pearl","Thea","Wren","Anika","Bella","Carmen","Dalia","Esme","Fern","Greta","Imani","Keiko","Lola"],masculine:["Marcus","Leo","Max","Theo","Felix","Oscar","Hugo","Jack","Liam","Noah","Owen","Ravi","Kai","Finn","Ezra","Milo","Jonas","Luca","Mateo","Nico","Omar","Otto","Reid","Seth","Tariq","Victor","Wes","Arlo","Bruno","Caleb","Dante","Elias","Gus","Hank","Idris","Jasper","Kenji","Lars","Miles","Ned","Abel","Boris","Cole","Diego","Emil","Frank","Grant","Ivan","Joel","Kofi"],neutral:["Alex","Sam","Robin","Riley","Jordan","Casey","Morgan","Quinn","Rowan","Sage","Skye","Avery","Charlie","Frankie","Jamie","Kit","Remy","Ash","Bo","Eden","Jules","Nova","Pixel","Echo","Ziggy","Dot","Onyx","Pip","Rio","Sunny","Tully","Indy","Lux","Moss","Bly"]},Go=(e,t)=>{let a=Number(e);return Number.isFinite(a)?Math.min(1,Math.max(0,a)):t},Ta=(e,t)=>e[Math.floor(t()*e.length)],uo=(e,t,a)=>e!=null&&t.includes(String(e))?String(e):a;function kn(e,t,a){let s=Array.isArray(e)?e:typeof e=="string"?e.split("|"):[],n=[];for(let r of s){let i=String(r??"").replace(/\s+/g," ").trim().slice(0,a);if(i&&!n.includes(i)&&n.push(i),n.length>=t)break}return n}function _o(e){return ka.find(t=>t.id===e)||null}function La(e){if(!e||e==="none")return null;let t=typeof e=="string"?{id:e}:e;if(typeof t!="object"||Array.isArray(t))return null;let a=_o(t.id)||ka[0],s={id:a.id,energy:Go(t.energy,a.energy),formality:Go(t.formality,a.formality),playfulness:Go(t.playfulness,a.playfulness),chattiness:Go(t.chattiness,a.chattiness),delivery:uo(t.delivery,il,a.delivery),mood:uo(t.mood,ll,a.mood),laugh:uo(t.laugh,cl,a.laughs[0]||""),think:uo(t.think,hl,a.thinks[0]||""),gesture:uo(t.gesture,ul,a.gestures[0]||""),openers:t.openers===void 0?a.openers.slice(0,3):kn(t.openers,8,80),closers:t.closers===void 0?a.closers.slice(0,2):kn(t.closers,8,80),catchphrase:String(t.catchphrase??"").replace(/\s+/g," ").trim().slice(0,80),petName:String(t.petName??"").replace(/[^\p{L}\p{N} '-]/gu,"").trim().slice(0,24),says:{}};if(t.says&&typeof t.says=="object")for(let[n]of rl){let r=kn(t.says[n],6,240);r.length&&JSON.stringify(r)!==JSON.stringify(a.says[n]||[])&&(s.says[n]=r)}return s}function mr(e){return{...(_o(e?.id)||ka[0]).says,...e?.says||{}}}function fr(e=Math.random,t=""){let a=_o(t)||Ta(ka,e),s=r=>Number(Math.min(1,Math.max(0,r+(e()-.5)*.24)).toFixed(2)),n=(r,i)=>{let l=r.slice(),u=[];for(;l.length&&u.length<i;)u.push(l.splice(Math.floor(e()*l.length),1)[0]);return u};return La({id:a.id,energy:s(a.energy),formality:s(a.formality),playfulness:s(a.playfulness),chattiness:s(a.chattiness),delivery:a.delivery,mood:a.mood,laugh:Ta(a.laughs,e),think:Ta(a.thinks,e),gesture:Ta(a.gestures,e),openers:n(a.openers,3),closers:n(a.closers,2),catchphrase:e()<.45?Ta(a.catchphrases,e):"",petName:Ta(a.petNames,e)})}function Bo(e,t={},a=Math.random){let s=_o(e?.id)||ka[0],n=String(t.name||"").trim()||"your guide",r=String(t.role||"").trim()||"guide",i=String(t.company||"").trim()||"this site";return Ta(s.greetings,a).replace(/\{bot\}/g,n).replace(/\{role\}/g,r).replace(/\{company\}/g,i)}function gr(e="neutral",t=Math.random,a=""){let s=Wn[e]||Wn.neutral,n=e!=="neutral"&&t()<.2?Wn.neutral:s;for(let r=0;r<6;r++){let i=Ta(n,t);if(i.toLowerCase()!==String(a).trim().toLowerCase())return i}return n[0]}function Ln(e){return String(e).replace(/\{bot\}/g,'<bot name="name"/>').replace(/\{role\}/g,'<bot name="role"/>').replace(/\{company\}/g,'<bot name="company"/>').replace(/\{daypart\}/g,'<get name="daypart"/>').replace(/\{,user\}/g,'<condition name="username"><li value="*">, <get name="username"/></li><li><condition name="callsyou"><li value="*">, <get name="callsyou"/></li></condition></li></condition>').replace(/\{user\}/g,'<get name="username"/>')}var pl=new Set(["cheerful","happy","excited"]),ur=new Set(["cheerful","happy","excited","calm","sad","serious","dramatic","urgent","gentle","soft","whisper","fast","slow","louder","softer","loud","quiet"]),dl=new Set(["laugh","chuckle","giggle"]),ml=/\[(?:sad|serious|sob|whimper|sigh)\b/i,fl=/^(?:oh|ah|aw+|well|hm+|sure|of course|okay|ok|yes|yeah|no|nope|sorry|thanks|thank|hi|hello|hey|wow|ooh|oops|um|uh|right|certainly|absolutely|great|lovely|nice|ha+|good|welcome|bye|goodbye|alas|behold|fine)\b/i,gl=new Set(["we","the","it","that","this","these","those","you","yes","no","sure","of","my","our","your","there","here","they","a","an","in","on","at","for","to","sorry","thanks","absolutely","certainly","if","when","all","one","some","most","just","right","as","with","from","by","not","what","how","why","where","each","every","any"]),Er=new Map(Object.entries({"i'm":"I am","you're":"you are","we're":"we are","they're":"they are","it's":"it is","that's":"that is","there's":"there is","here's":"here is","what's":"what is","who's":"who is","where's":"where is","how's":"how is","let's":"let us","don't":"do not","doesn't":"does not","didn't":"did not","can't":"cannot","won't":"will not","isn't":"is not","aren't":"are not","wasn't":"was not","weren't":"were not","couldn't":"could not","shouldn't":"should not","wouldn't":"would not","haven't":"have not","hasn't":"has not","hadn't":"had not","i've":"I have","you've":"you have","we've":"we have","they've":"they have","i'll":"I will","you'll":"you will","we'll":"we will","they'll":"they will","it'll":"it will","that'll":"that will","i'd":"I would","you'd":"you would","we'd":"we would","they'd":"they would"})),El=new RegExp(`\\b(?:${[...Er.keys()].map(e=>e.replace("'","['\u2019]")).join("|")})(?![\\p{L}'\u2019])`,"giu"),Or=[["do not","don't"],["does not","doesn't"],["did not","didn't"],["can not","can't"],["cannot","can't"],["will not","won't"],["is not","isn't"],["are not","aren't"],["i am","I'm"],["you are","you're"],["we are","we're"],["they are","they're"],["it is","it's"],["that is","that's"],["there is","there's"],["what is","what's"],["i will","I'll"],["i would","I'd"]],Ol=new RegExp(`\\b(${Or.map(([e])=>e.replace(" ","\\s+")).join("|")})(?=\\s+[\\p{L}])`,"giu"),yl=new Map(Or),pr=(e,t)=>/^\p{Lu}/u.test(e)&&!/^I\b/.test(t)?t[0].toUpperCase()+t.slice(1):t;function Al(e,t){let a=e;return t.formality>=.7?(a=a.replace(/\b(it|that|there|what|who|he|she)['’]s(\s+(?:been|got)\b)/giu,(s,n,r)=>`${n} has${r}`),a=a.replace(/\b(is|are|was|were|do|does|did|have|has|had|would|could|should|ca|wo)n['’]t(\s+)(it|you|we|they|he|she|i|that|there|this)\b/giu,(s,n,r,i)=>{let l=n.toLowerCase(),u=l==="ca"?"can":l==="wo"?"will":l;return`${/^\p{Lu}/u.test(n)?u[0].toUpperCase()+u.slice(1):u}${r}${i} not`}),a=a.replace(El,s=>pr(s,Er.get(s.toLowerCase().replace("\u2019","'"))))):t.formality<=.25&&(a=a.replace(Ol,s=>pr(s,yl.get(s.toLowerCase().replace(/\s+/g," "))))),t.energy<.3&&(a=a.replace(/!+(?=\s|$|["')\]])/g,".").replace(/\?\./g,"?")),a}function Tl(e,t,a){let s=[];for(let n of e.split(",")){let r=n.trim(),i=r.split(/[\s=]/)[0].toLowerCase(),l=r.slice(i.length);if(t.energy<.3&&pl.has(i))s.push(`calm${l}`);else if(dl.has(i)&&!a){if(t.playfulness<.2)continue;s.push(`${t.laugh||i}${l}`)}else i==="hmm"&&t.think&&!a?s.push(`${t.think}${l}`):s.push(r)}return s.length?`[${s.join(", ")}]`:""}function dr(e,t,a,s){if(!a.length)return"";let n=a.join("|"),r=e[t];if(!r||r.signature!==n||!r.left.length){let i=a.map((l,u)=>u).sort(()=>s()-.5);r&&r.signature===n&&i.length>1&&i[0]===r.last&&i.push(i.shift()),r=e[t]={signature:n,left:i,last:r&&r.signature===n?r.last:-1}}return r.last=r.left.shift(),a[r.last]}function yr(e,t,a={}){let s=String(e||"");if(!t||!s.trim())return s;let n=a.rng||Math.random,r=a.memory||{},i=a.kind||"chat",l=!!a.gentle||ml.test(s),u=s.split(/(\[[^\]\n]*\])/),h=!1;for(let f=0;f<u.length;f++)if(f%2===1){let g=u[f].slice(1,-1),E=g.trim().split(/[\s=]/)[0].toLowerCase();E==="sing"&&(h=!0),h||(u[f]=Tl(g,t,!1)),E==="/sing"&&(h=!1)}else h||(u[f]=Al(u[f],t));let c=u.join("").replace(/[ \t]{2,}/g," ").trim();if(!c)return s;let o=/^(?:\s*\[[^\]\n]*\])*\s*/.exec(c)[0],d=c.replace(/\[[^\]\n]*\]/g," ").trim().split(/\s+/).filter(Boolean),p=[...c.matchAll(/\[([^\]\n]*)\]/g)].some(f=>f[1].split(",").some(g=>{let E=g.trim().split(/[\s=]/)[0].toLowerCase();return E&&!E.startsWith("/")&&!ur.has(E)&&!["reset","pause","inhale"].includes(E)})),m=!l&&(i==="answer"||i==="chat")&&!/\[sing\b/i.test(c);if(t.energy>.75&&!l&&i!=="fallback"&&i!=="context"&&!c.includes("!")){let f=c.slice(o.length),g=/^([^.!?\[\]]{6,70})\.(?=\s|$)/.exec(f);g&&!/[\d@/:]/.test(g[1])&&g[1].trim().split(/\s+/).length<=9&&(c=`${o}${g[1]}!${f.slice(g[0].length)}`)}if(m){let f=(i==="answer"?1:.6)*t.chattiness,g=c.slice(o.length),E=!1;if(t.openers.length&&d.length>=4&&!fl.test(g)&&n()<f*.6){let R=dr(r,"openers",t.openers,n),W=/^[\p{L}']+/u.exec(g)?.[0]||"",C=R.endsWith(",")&&gl.has(W.toLowerCase())&&W!=="I"?g[0].toLowerCase()+g.slice(1):g;c=`${o}${R} ${C}`,E=!0}let T=/\?\s*(?:\[[^\]\n]*\]\s*)*$/.test(c);!E&&!T&&!a.varied&&d.length>=4&&(r.sinceCatchphrase=(r.sinceCatchphrase||0)+1,t.catchphrase&&r.sinceCatchphrase>=4&&n()<f*.3?(c=`${c} ${t.catchphrase}`,r.sinceCatchphrase=0,E=!0):t.closers.length&&n()<f*.45&&(c=`${c} ${dr(r,"closers",t.closers,n)}`,E=!0)),t.gesture&&!p&&n()<.15+t.playfulness*.3&&(c=`${c} [${t.gesture}]`)}return t.delivery&&!l&&!a.voicestyle&&([...o.matchAll(/\[([^\]\n]*)\]/g)].flatMap(g=>g[1].split(",").map(E=>E.trim().split(/[\s=]/)[0].toLowerCase())).some(g=>ur.has(g))||(c=`[${t.delivery}] ${c}`)),c}function Ar(e,t){let a={},s=e.attrs||{};for(let i of["id","energy","formality","playfulness","chattiness","delivery","mood","laugh","think","gesture","catchphrase"])s[i]!==void 0&&(a[i]=s[i]);s.name!==void 0&&a.id===void 0&&(a.id=String(s.name).toLowerCase()),s.petname!==void 0&&(a.petName=s.petname);let n={},r={opener:[],closer:[]};for(let i of e.children||[])if(i.type==="element"){if(i.tag==="opener"||i.tag==="closer")r[i.tag].push(...t(i).split("|"));else if(i.tag==="catchphrase")a.catchphrase=t(i);else if(i.tag==="say"&&i.attrs.name){let l=(i.children||[]).filter(u=>u.type==="element"&&u.tag==="li");n[String(i.attrs.name).toLowerCase()]=l.length?l:[{type:"element",tag:"li",attrs:{},children:i.children||[]}]}}return r.opener.length&&(a.openers=r.opener),r.closer.length&&(a.closers=r.closer),{fields:a,says:n}}var Tr={amp:"&",lt:"<",gt:">",quot:'"',apos:"'",nbsp:" "};function Dn(e){return String(e).replace(/&(#x?[0-9a-fA-F]+|[a-zA-Z]+);/g,(t,a)=>{if(a[0]==="#"){let s=a[1].toLowerCase()==="x"?parseInt(a.slice(2),16):parseInt(a.slice(1),10);return Number.isFinite(s)?String.fromCodePoint(s):t}return Object.prototype.hasOwnProperty.call(Tr,a)?Tr[a]:t})}function Il(e){return String(e).replace(/&/g,"&amp;").replace(/</g,"&lt;").replace(/>/g,"&gt;").replace(/"/g,"&quot;")}function ha(e,t){let a=1;for(let s=0;s<t&&s<e.length;s++)e.charCodeAt(s)===10&&a++;return a}function Sl(e){let t={},a=/([a-zA-Z_:][\w:.-]*)\s*=\s*(?:"([^"]*)"|'([^']*)')/g,s;for(;(s=a.exec(e))!==null;)t[s[1].toLowerCase()]=Dn(s[2]!==void 0?s[2]:s[3]);return t}function Ir(e){let t=String(e||""),a={type:"element",tag:"__root__",attrs:{},children:[]},s=[a],n=0,r=1,i=0,l=u=>{for(;i<u;i++)t.charCodeAt(i)===10&&r++;return r};for(;n<t.length;){let u=t.indexOf("<",n);if(u<0){let T=t.slice(n);T&&s[s.length-1].children.push({type:"text",value:Dn(T)});break}if(u>n){let T=t.slice(n,u);s[s.length-1].children.push({type:"text",value:Dn(T)})}if(t.startsWith("<!--",u)){let T=t.indexOf("-->",u+4);if(T<0)throw new Error(`Unclosed XML comment starting at line ${ha(t,u)}`);n=T+3;continue}if(t.startsWith("<![CDATA[",u)){let T=t.indexOf("]]>",u+9);if(T<0)throw new Error(`Unclosed CDATA section starting at line ${ha(t,u)}`);s[s.length-1].children.push({type:"text",value:t.slice(u+9,T)}),n=T+3;continue}if(t.startsWith("<?",u)){let T=t.indexOf("?>",u+2);if(T<0)throw new Error(`Unclosed XML declaration starting at line ${ha(t,u)}`);n=T+2;continue}if(t.startsWith("<!",u)){let T=t.indexOf(">",u+2);if(T<0)throw new Error(`Unclosed <! declaration at line ${ha(t,u)}`);n=T+1;continue}let h=u+1,c="";for(;h<t.length;){let T=t[h];if(c)T===c&&(c="");else if(T==='"'||T==="'")c=T;else if(T===">")break;h++}if(h>=t.length)throw new Error(`Unclosed '<' tag starting at line ${ha(t,u)}`);let o=t.slice(u+1,h).trim();if(n=h+1,!o)throw new Error(`Empty <> tag at line ${ha(t,u)}`);if(o[0]==="/"){let T=o.slice(1).trim().toLowerCase();if(s.length<=1)throw new Error(`Unexpected closing tag </${T}> at line ${ha(t,u)}`);let R=s.pop();if(R.tag!==T)throw new Error(`Mismatched closing tag </${T}> at line ${ha(t,u)} (expected </${R.tag}> opened at line ${R.line})`);R.end=n;continue}let d=o.endsWith("/"),p=d?o.slice(0,-1).trim():o,m=/^([a-zA-Z_:][\w:.-]*)([\s\S]*)$/.exec(p);if(!m)throw new Error(`Invalid tag syntax <${o}> at line ${ha(t,u)}`);let f=m[1].toLowerCase(),g=Sl(m[2]||""),E={type:"element",tag:f,attrs:g,children:[],line:l(u),start:u,end:d?n:-1};s[s.length-1].children.push(E),d||s.push(E)}if(s.length>1){let u=s[s.length-1];throw new Error(`Unclosed tag <${u.tag}> opened at line ${u.line}`)}return a}var bl=[[/\bwhat's\b/gi,"what is"],[/\bwho's\b/gi,"who is"],[/\bwhere's\b/gi,"where is"],[/\bwhen's\b/gi,"when is"],[/\bhow's\b/gi,"how is"],[/\bit's\b/gi,"it is"],[/\bthat's\b/gi,"that is"],[/\bthere's\b/gi,"there is"],[/\bhere's\b/gi,"here is"],[/\bhe's\b/gi,"he is"],[/\bshe's\b/gi,"she is"],[/\bi'm\b/gi,"i am"],[/\byou're\b/gi,"you are"],[/\bwe're\b/gi,"we are"],[/\bthey're\b/gi,"they are"],[/\bwhat're\b/gi,"what are"],[/\bi've\b/gi,"i have"],[/\byou've\b/gi,"you have"],[/\bwe've\b/gi,"we have"],[/\bthey've\b/gi,"they have"],[/\bi'll\b/gi,"i will"],[/\byou'll\b/gi,"you will"],[/\bwe'll\b/gi,"we will"],[/\bit'll\b/gi,"it will"],[/\bthat'll\b/gi,"that will"],[/\bi'd\b/gi,"i would"],[/\byou'd\b/gi,"you would"],[/\bcan't\b/gi,"cannot"],[/\bwon't\b/gi,"will not"],[/\bdon't\b/gi,"do not"],[/\bdoesn't\b/gi,"does not"],[/\bdidn't\b/gi,"did not"],[/\bisn't\b/gi,"is not"],[/\baren't\b/gi,"are not"],[/\bwasn't\b/gi,"was not"],[/\bweren't\b/gi,"were not"],[/\bhaven't\b/gi,"have not"],[/\bhasn't\b/gi,"has not"],[/\bcouldn't\b/gi,"could not"],[/\bwouldn't\b/gi,"would not"],[/\bshouldn't\b/gi,"should not"],[/\bain't\b/gi,"is not"],[/\by'all\b/gi,"you all"],[/\blet's\b/gi,"let us"]],Jo={U:"YOU",UR:"YOUR",R:"ARE",YA:"YOU",PLS:"PLEASE",PLZ:"PLEASE",THX:"THANKS",THNX:"THANKS",THANX:"THANKS",TY:"THANK YOU",TYSM:"THANK YOU",THANKYOU:"THANK YOU",IM:"I AM",IVE:"I HAVE",DONT:"DO NOT",CANT:"CANNOT",WONT:"WILL NOT",DIDNT:"DID NOT",DOESNT:"DOES NOT",ISNT:"IS NOT",ARENT:"ARE NOT",WASNT:"WAS NOT",HAVENT:"HAVE NOT",COULDNT:"COULD NOT",WOULDNT:"WOULD NOT",SHOULDNT:"SHOULD NOT",WHATS:"WHAT IS",HOWS:"HOW IS",WHERES:"WHERE IS",WHOS:"WHO IS",THATS:"THAT IS",THERES:"THERE IS",YOURE:"YOU ARE",THEYRE:"THEY ARE",WANNA:"WANT TO",GONNA:"GOING TO",GOTTA:"GOT TO",GIMME:"GIVE ME",LEMME:"LET ME",KINDA:"KIND OF",DUNNO:"DO NOT KNOW",IDK:"I DO NOT KNOW",YEA:"YES",YEAH:"YES",YEP:"YES",YUP:"YES",YEH:"YES",NOPE:"NO",NAH:"NO",OKAY:"OK",OKEY:"OK",K:"OK",KK:"OK",ALRIGHT:"OK",HIYA:"HI",HEYA:"HEY",HELO:"HELLO",HULLO:"HELLO",SUP:"WHAT IS UP",WASSUP:"WHAT IS UP",WHATSUP:"WHAT IS UP",CYA:"SEE YOU",L8R:"LATER",GR8:"GREAT",B4:"BEFORE",CUZ:"BECAUSE",COZ:"BECAUSE",BC:"BECAUSE",THO:"THOUGH",BTW:"BY THE WAY",FAVOURITE:"FAVORITE",COLOUR:"COLOR",FAV:"FAVORITE",FAVE:"FAVORITE",FAVOURITES:"FAVORITES",LETS:"LET US",YOUVE:"YOU HAVE",WEVE:"WE HAVE",THEYVE:"THEY HAVE",YOULL:"YOU WILL",AINT:"IS NOT",HASNT:"HAS NOT",WERENT:"WERE NOT",HES:"HE IS",SHES:"SHE IS",GUNNA:"GOING TO",WHATCHA:"WHAT ARE YOU",GOODNIGHT:"GOOD NIGHT",GOODMORNING:"GOOD MORNING",GNIGHT:"GOOD NIGHT",GN:"GOOD NIGHT",GM:"GOOD MORNING",NVM:"NEVER MIND",IDC:"I DO NOT CARE",ILY:"I LOVE YOU",WYD:"WHAT ARE YOU DOING",HBU:"HOW ABOUT YOU",WBU:"HOW ABOUT YOU",HRU:"HOW ARE YOU",GG:"GOOD GAME",TTYL:"TALK TO YOU LATER",IKR:"I KNOW RIGHT",SRY:"SORRY",PPL:"PEOPLE",ABT:"ABOUT",TMRW:"TOMORROW",TMR:"TOMORROW",TOMOZ:"TOMORROW",TDY:"TODAY",BDAY:"BIRTHDAY",RN:"RIGHT NOW",TBH:"HONESTLY",NGL:"HONESTLY",THNKS:"THANKS",THANKU:"THANK YOU",PLZZ:"PLEASE",PLSS:"PLEASE",MSG:"MESSAGE",TILL:"UNTIL",TIL:"UNTIL"},Hl=/^\s*(?:(?:what(?:'s|\s+is)|whats|calculate|compute|solve|evaluate|work\s+out|how\s+much\s+is)\b[\s:]*)?/i;function wl(e){let t=Hl.exec(e)[0],a=e.slice(t.length).replace(/[\s?=]+$/,"");return!/^[\d\s.,+\-−–*×xX/÷^%()]+$/.test(a)||!/\d/.test(a)||!/[+\-−–*×xX/÷^%]/.test(a)||!(t.trim()!==""||/[+*×^÷]/.test(a)||/\d\s+[-−–/]\s+\d/.test(a)||/\d\s*[xX]\s*\d/.test(a))?e:t+a.replace(/(\d),(?=\d{3}(?!\d))/g,"$1").replace(/\(/g," OPEN ").replace(/\)/g," CLOSE ").replace(/\+/g," PLUS ").replace(/[-−–]/g," MINUS ").replace(/[*×xX]/g," TIMES ").replace(/[/÷]/g," DIVIDED BY ").replace(/\^/g," TO THE POWER OF ").replace(/%/g," PERCENT ")}function st(e,t=!1){let a=String(e||"").replace(/[‘’ʼ`´]/g,"'").trim();t||(a=wl(a)),a=a.replace(/(\d)\.(?=\d)/g,"$1 POINT "),t||(a=a.replace(/(\d)\s*%/g,"$1 PERCENT ").replace(/(\d)\s*\+\s*(?=\d)/g,"$1 PLUS "));for(let[n,r]of bl)a=a.replace(n,r);a=a.replace(/&/g," and ").toUpperCase(),a=a.replace(t?/[^A-Z0-9*_^#$ ]+/g:/[^A-Z0-9 ]+/g," ");let s=[];for(let n of a.split(/\s+/))n&&s.push(Object.prototype.hasOwnProperty.call(Jo,n)?Jo[n]:n);return s.join(" ")}function Sr(e){let t=Zt(e).trim();if(!t)return[""];let a=t.split(/(?<=[.!?])\s+/).map(s=>s.trim()).filter(Boolean);return a.length?a:[t]}var Nl=new Set(["HI","HELLO","HEY","HOWDY","YO","GREETINGS","HI THERE","HELLO THERE","HEY THERE"]);function br(e){let t=String(e||"").split(/(?<=[.!?…])\s+|\n+/).map(a=>a.trim()).filter(a=>/[A-Za-z0-9]/.test(a));return t.length?t:[String(e||"").trim()]}function Zt(e){return String(e||"").replace(/\[sing[^\]]*\]([\s\S]*?)\[\/sing\]/gi,(t,a)=>{let s="",n=!1;for(let r of a.split(/\s+/)){let i=r.indexOf("=");if(i<=0)continue;let l=r.slice(i+1).replace(/~/g,""),u=l.replace(/-$/,"");u&&(s+=(s&&!n?" ":"")+u,n=l.endsWith("-"))}return s?`\u266A ${s} \u266A`:"\u266A (singing) \u266A"}).replace(/\[[a-zA-Z_/][^\]]*\]/g,"").replace(/\s{2,}/g," ").replace(/\s+([,.!?;:])/g,"$1").trim()}var Yr=["wave","wink","nod","smile","laugh","think","surprised","shake","shrug","tilt","bow","thumbsup","blink","lookleft","lookright","lookup","lookdown","walk","dance","stretch","squat","rest"],Hr={grin:"smile",giggle:"laugh",chuckle:"laugh",hmm:"think",surprise:"surprised",headshake:"shake",thumbup:"thumbsup"},Pn={happy:"happy",cheerful:"happy",excited:"excited",calm:"calm",gentle:"calm",soft:"calm",sad:"sad",serious:"serious",dramatic:"serious",urgent:"serious",angry:"serious",laughing:"happy",chuckling:"happy",giggling:"happy",reset:"",normal:"",modal:"","/voice":"","/laughing":"","/chuckling":"","/giggling":""},Xn={laugh:1270,chuckle:890,giggle:1150,guffaw:2890,cackle:1700,snicker:790,hoho:1110,hehe:1e3,nervous:1150,evil:1990,exhale:560,gasp:320,sigh:1110,yawn:1990,sniff:340,pant:1220,phew:780,hmm:670,mm:660,mhm:560,"uh-huh":560,"uh-uh":540,"uh-oh":690,uh:430,um:580,huh:360,aha:630,oh:520,ooh:670,aww:820,ahh:830,ugh:410,eww:690,hum:1710,groan:1020,scream:990,sob:2900,whimper:990,shh:940,psst:440,tsk:470,kiss:660,brr:860,grr:890,raspberry:690,whistle:1040,fweet:430,cough:810,ahem:760,hiccup:330,sneeze:890,snore:2140},Jn=Object.keys(Xn);function Ur(e){let t=e.split("=")[0].toLowerCase().replace(/_/g,"-");return Object.prototype.hasOwnProperty.call(Xn,t)?t:""}var Ml={laugh:"(laughs)",chuckle:"(chuckles)",giggle:"(giggles)",guffaw:"(roars with laughter)",cackle:"(cackles)",snicker:"(snickers)",hoho:"ho ho ho!",hehe:"heh heh",nervous:"(laughs nervously)",evil:"(evil laugh)",exhale:"(breathes out)",gasp:"(gasps)",sigh:"(sighs)",yawn:"(yawns)",sniff:"(sniffs)",pant:"(pants)",phew:"phew!",hmm:"hmm",mm:"mmm",mhm:"mm-hm","uh-huh":"uh-huh","uh-uh":"uh-uh","uh-oh":"uh-oh!",uh:"uh",um:"um",huh:"huh?",aha:"aha!",oh:"oh!",ooh:"ooh!",aww:"aww",ahh:"ahh",ugh:"ugh",eww:"eww!",hum:"(hums)",groan:"(groans)",scream:"(screams)",sob:"(sobs)",whimper:"(whimpers)",shh:"shh!",psst:"psst!",tsk:"tsk tsk",kiss:"mwah!",brr:"brr!",grr:"grr!",raspberry:"(blows a raspberry)",whistle:"(whistles)",fweet:"(whistles)",cough:"(coughs)",ahem:"ahem",hiccup:"hic!",sneeze:"achoo!",snore:"(snores)"};function xn(e){let t=/^\[([a-z-]+)\]$/i.exec(String(e||""));return t?Ml[t[1].toLowerCase()]||`(${t[1].toLowerCase()})`:String(e||"")}var Rl={thumbsup:"Thumbs up",lookleft:"Look left",lookright:"Look right",lookup:"Look up",lookdown:"Look down",shake:"Shake head"};function qa(e){return typeof e=="string"&&/^[A-Za-z][A-Za-z0-9_-]{0,63}$/.test(e)}function vn(e){return e.children.filter(t=>t.tag==="stop"&&qa(t.attrs.target))}function Qn(e){if(e?.displayText)return e.displayText;let t=[];for(let s of e?.cues||[])if(s.type==="action"&&s.sound)t.push(xn(`[${s.name}]`));else if(s.name&&(s.type==="action"||s.type==="mood")){let n=Rl[s.name]||s.name.charAt(0).toUpperCase()+s.name.slice(1);t.push(`[${n}]`)}let a=e?.showcase||e?.tour?.[0]?.target;return a&&t.push(`[Show ${a}]`),t.join(" ")}var Gn=new Set("cheerful happy excited calm sad serious dramatic urgent fast slow louder softer whisper gentle soft loud quiet laughing chuckling giggling /laughing /chuckling /giggling /whisper pause inhale reset male female deep husky bright crisp elder mellow woman_a woman_b man_a man_b soprano alto tenor baritone bass_singer folds pulse modal normal /voice".split(" "));function _n(e){let t=e.split("=")[0].toLowerCase().replace(/[-_]/g,"");return Yr.includes(t)?t:Ft(Hr,t)?Hr[t]:""}function wr(e){let t=/=\s*([0-9]*\.?[0-9]+)\s*(ms|s)?$/i.exec(e);if(!t)return 0;let a=parseFloat(t[1]);return Math.round(Math.max(150,Math.min(8e3,(t[2]||"s").toLowerCase()==="ms"?a:a*1e3)))}var Wl=e=>e.split(/[\s-]+/).filter(t=>/[A-Za-z0-9]/.test(t)).reduce((t,a)=>t+(/^[^A-Za-z]*cannot[^A-Za-z]*$/i.test(a)?2:1),0),kl=e=>e.split(/\s+/).filter(t=>/=./.test(t)).length;function Oo(e){let t=String(e||""),a=[],s="",n=0,r=0,i=p=>{r&&(p.pauseMs=r),a.push(p)},l=!1,u=p=>{s+=p,n+=l?kl(p):Wl(p)},h=/\[([^\]]*)\]/g,c=0,o;for(;(o=h.exec(t))!==null;){u(t.slice(c,o.index)),c=o.index+o[0].length;let p=o[1].trim();if(!/^[a-zA-Z_/]/.test(p)){u(o[0]);continue}let m=p.toLowerCase();if(m==="/sing"){l=!1,s+=o[0];continue}if(/^sing\b/.test(m)||/[,\s]sing\b/.test(m)){l=!0,s+=o[0];continue}let f=p.split(/[,\s]+/).filter(Boolean),g=[];for(let E of f){let T=Ur(E);if(T){i({type:"action",name:T,word:n,ms:wr(E)||Xn[T],sound:!0}),n+=1,g.push(E);continue}let R=_n(E);if(R){let U=wr(E);i(U?{type:"action",name:R,word:n,ms:U}:{type:"action",name:R,word:n});continue}let W=E.toLowerCase(),C=/^pause=(\d+(?:\.\d+)?|\.\d+)(ms|s)?$/.exec(W);if(C){let U=C[2]?C[2]==="s":C[1].includes(".");r+=Math.max(10,Math.min(1e4,Number(C[1])*(U?1e3:1)))}Object.prototype.hasOwnProperty.call(Pn,W)&&i({type:"mood",name:Pn[W],word:n}),(E.includes("=")||Gn.has(W))&&g.push(W==="soft"?"style=soft":E)}g.length===f.length&&g.every((E,T)=>E===f[T])?s+=o[0]:g.length&&(s+=`[${g.join(", ")}]`)}return u(t.slice(c)),{speechText:Ul(s).replace(/[ \t]{2,}/g," ").replace(/[ \t]+([,.!?;:])/g,"$1").trim(),cues:a,wordCount:n}}var Ll={Mon:"Monday",Tue:"Tuesday",Tues:"Tuesday",Wed:"Wednesday",Thu:"Thursday",Thur:"Thursday",Thurs:"Thursday",Fri:"Friday",Sat:"Saturday",Sun:"Sunday"},Cr=String.raw`(?:\s?[-–&,/]\s?|\s+(?:to|and|or|through|until)\s+)`,vl=new RegExp(String.raw`(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)[a-z]*\.?${Cr}$`),Yl=new RegExp(String.raw`^${Cr}(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)`);function Ul(e){return String(e).replace(/\b(Mon|Tues?|Wed|Thu(?:rs?)?|Fri|Sat|Sun)\b\.?/g,(t,a,s,n)=>{let r=n.slice(Math.max(0,s-16),s),i=n.slice(s+t.length,s+t.length+16);if(!(vl.test(r)||Yl.test(i)||/^\s*:?\s*\d/.test(i)||/\b(?:on|every|each|until|till|from|since|by|this|next|last)\s+$/i.test(r)))return t;let u=t.endsWith(".")&&/^(?:\s+[A-Z"“]|\s*$)/.test(n.slice(s+t.length));return Ll[a]+(u?".":"")}).replace(/\b(Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday|\d{1,2}(?::\d\d)?\s?(?:am|pm)?)\s?[-–]\s?(?=Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday|\d{1,2}(?::\d\d)?\s?(?:am|pm))/gi,"$1 to ").replace(/(^|[^\d.–-])(\d{1,2})\s?[-–]\s?(\d{1,2})(?![-–\d])/g,"$1$2 to $3").replace(/(^|[^\w$.(])(\(?\+?\d[\d ().-]{5,}\d)(?![\w%])/g,(t,a,s)=>{let n=s.trim(),r=n.replace(/\D/g,"");if(!(/^\(?\+/.test(n)||r.length>=9||/^\d{3}[-.]\d{4}$/.test(n))||/^\d{1,2}[.-]\d{1,2}[.-]\d{2,4}$/.test(n))return t;let l=n.replace(/\+/,"").split(/[ ().-]+/).filter(Boolean).map(u=>u.split("").join(" "));return`${a}${n.includes("+")?"plus ":""}${l.join(", ")}`})}var Cl=[[/\bi am\b/gi,"__P_YOU_ARE__"],[/\byou are\b/gi,"__P_I_AM__"],[/\bmy\b/gi,"__P_YOUR__"],[/\byour\b/gi,"__P_MY__"],[/\bmine\b/gi,"__P_YOURS__"],[/\byours\b/gi,"__P_MINE__"],[/\bmyself\b/gi,"__P_YOURSELF__"],[/\byourself\b/gi,"__P_MYSELF__"],[/\bi\b/gi,"__P_YOU__"],[/\bme\b/gi,"__P_YOU__"]];function Dl(e){let t=String(e||"");for(let[a,s]of Cl)t=t.replace(a,s);return t.replace(/__P_YOU_ARE__/g,"you are").replace(/__P_I_AM__/g,"I am").replace(/__P_YOUR__/g,"your").replace(/__P_MY__/g,"my").replace(/__P_YOURS__/g,"yours").replace(/__P_MINE__/g,"mine").replace(/__P_YOURSELF__/g,"yourself").replace(/__P_MYSELF__/g,"myself").replace(/__P_YOU__/g,"you")}var Ka={ZERO:0,ONE:1,TWO:2,THREE:3,FOUR:4,FIVE:5,SIX:6,SEVEN:7,EIGHT:8,NINE:9,TEN:10,ELEVEN:11,TWELVE:12,THIRTEEN:13,FOURTEEN:14,FIFTEEN:15,SIXTEEN:16,SEVENTEEN:17,EIGHTEEN:18,NINETEEN:19,TWENTY:20,THIRTY:30,FORTY:40,FIFTY:50,SIXTY:60,SEVENTY:70,EIGHTY:80,NINETY:90},po={HUNDRED:100,THOUSAND:1e3,MILLION:1e6,BILLION:1e9},Ft=(e,t)=>Object.prototype.hasOwnProperty.call(e,t);function Zn(e,t){let a=e[t];if(a===void 0)return null;if(/^\d+$/.test(a)){let u=Number(a),h=t+1;return e[h]==="POINT"&&/^\d+$/.test(e[h+1]||"")&&(u=+`${a}.${e[h+1]}`,h+=2),Ft(po,e[h]||"")&&(u*=po[e[h]],h++),{value:u,next:h}}let s=0,n=0,r=!1,i=t;for((a==="A"||a==="AN")&&Ft(po,e[t+1]||"")&&(n=1,r=!0,i=t+1);i<e.length;i++){let u=e[i];if(Ft(Ka,u))n+=Ka[u],r=!0;else if(u==="HUNDRED"&&r)n=(n||1)*100;else if(Ft(po,u)&&r)s+=(n||1)*po[u],n=0;else{if(u==="AND"&&r&&Ft(Ka,e[i+1]||""))continue;break}}if(!r)return null;let l=s+n;if(e[i]==="POINT"){let u="",h=i+1;for(;h<e.length;h++){let c=e[h];if(/^\d+$/.test(c))u+=c;else if(Ft(Ka,c)&&Ka[c]<=9)u+=Ka[c];else break}u&&(l=+`${l}.${u}`,i=h)}return{value:l,next:i}}var Pl=new Set("WHAT IS ARE WHATS CALCULATE COMPUTE SOLVE EVALUATE WORK OUT HOW MUCH TELL ME CAN YOU PLEASE DOES DO THE".split(" ")),Gl=new Set("PLUS MINUS TIMES DIVIDED MULTIPLIED OVER TAKE ADD SUBTRACT SQUARED CUBED".split(" ")),_l=new Set("EQUAL EQUALS EQ PLEASE IS MAKE MAKES".split(" "));function Dr(e){return String(e).toUpperCase().replace(/(\d),(?=\d{3}(?!\d))/g,"$1").replace(/(\d)\.(?=\d)/g,"$1 POINT ").replace(/([A-Z])-(?=[A-Z])/g,"$1 ").replace(/<=/g," LE ").replace(/>=/g," GE ").replace(/!=/g," NE ").replace(/={1,2}/g," EQ ").replace(/</g," LT ").replace(/>/g," GT ").replace(/\(/g," OPEN ").replace(/\)/g," CLOSE ").replace(/\+/g," PLUS ").replace(/[-−–]/g," MINUS ").replace(/[*×]/g," TIMES ").replace(/[/÷]/g," OVER ").replace(/\^/g," POWER ").replace(/%/g," PERCENT ").replace(/(\d)\s*X\s*(?=\d)/g,"$1 TIMES ").replace(/[^A-Z0-9 ]+/g," ").trim().split(/\s+/).filter(Boolean)}function Bn(e){let t=Dr(e),a=0;for(;a<t.length&&Pl.has(t[a]);)a++;let s=t.length;for(;s>a&&_l.has(t[s-1]);)s--;let n=t.slice(a,s);if(!n.length||n.length>40)return null;let r=n[0];if(r==="DIVIDE"||r==="MULTIPLY"||r==="TIMES"){let g=n.indexOf("BY");g>1&&(n=[...n.slice(1,g),r==="DIVIDE"?"OVER":"TIMES",...n.slice(g+1)])}else if(r==="ADD"||r==="SUM"){let g=n[1]==="UP"||n[1]==="OF"?2:1,E=n.findIndex((T,R)=>R>g&&(T==="TO"||T==="AND"||T==="PLUS"));E>g&&(n=[...n.slice(g,E),"PLUS",...n.slice(E+1)])}else if(r==="SUBTRACT"){let g=n.indexOf("FROM");g>1&&(n=[...n.slice(g+1),"MINUS",...n.slice(1,g)])}let i=0,l=0,u=(...g)=>{for(let E=0;E<g.length;E++)if(n[i+E]!==g[E])return!1;return i+=g.length,!0},h=(g="syntax")=>{throw new Error(g)},c,o=()=>{if(u("OPEN")){let E=c();return u("CLOSE")||h(),E}let g=Zn(n,i);return g||h(),i=g.next,g.value},d=()=>{let g=o();for(;;){if(u("SQUARED"))g*=g;else if(u("CUBED"))g**=3;else if(n[i]==="PERCENT"&&n[i+1]!=="OF")i++,g/=100;else return g;l++}},p,m=()=>{let g=d();return u("TO","THE","POWER","OF")||u("TO","THE","POWER")||u("RAISED","TO")||u("POWER")?(l++,g**p()):g};p=()=>{if(u("MINUS")||u("NEGATIVE"))return-p();if(u("PLUS")||u("THE"))return p();if(u("SQUARE","ROOT","OF")||u("SQUARE","ROOT")||u("SQRT")||u("ROOT","OF")){l++;let g=p();return g<0&&h(),Math.sqrt(g)}return u("HALF","OF")||u("HALF")?(l++,p()/2):u("DOUBLE")||u("TWICE")?(l++,p()*2):u("TRIPLE")?(l++,p()*3):m()};let f=()=>{let g=p();for(;;){if(u("TIMES")||u("MULTIPLIED","BY")||u("X"))g*=p();else if(u("DIVIDED","BY")||u("OVER")){let E=p();E===0&&h("div0"),g/=E}else if(u("MOD")||u("MODULO")){let E=p();E===0&&h("div0"),g%=E}else if(u("PERCENT","OF"))g=g/100*p();else return g;l++}};c=()=>{let g=f();for(;;){if(u("PLUS")||u("ADDED","TO")||u("ADD"))g+=f();else if(u("MINUS")||u("TAKE","AWAY")||u("SUBTRACT"))g-=f();else return g;l++}};try{let g=c(),E=n[i];if(E==="LT"||E==="GT"||E==="LE"||E==="GE"||E==="EQ"||E==="NE"){i++;let T=c();l++,g=E==="LT"?g<T:E==="GT"?g>T:E==="LE"?g<=T:E==="GE"?g>=T:E==="EQ"?g===T:g!==T}return i!==n.length||typeof g=="number"&&!Number.isFinite(g)?null:{value:g,ops:l}}catch(g){return g.message==="div0"?{divideByZero:!0,value:NaN,ops:1}:null}}function Bl(e,t){if(t!==void 0&&t!==""){let a=Math.max(0,Math.min(10,parseInt(t,10)||0));return String(Number(e.toFixed(a)))}return String(Math.round(e*1e8)/1e8)}function Pr(e){let t=[];return/IES$/.test(e)&&t.push(`${e.slice(0,-3)}Y`),/(CH|SH|X|SS|O)ES$/.test(e)&&t.push(e.slice(0,-2)),/[^S]S$/.test(e)&&t.push(e.slice(0,-1)),t}function Nr(e){let t=new Set,a=1;for(let s of e){let n=st(s,!1);n&&(t.add(n),a=Math.max(a,n.split(" ").length))}return{maxWords:a,phrases:t,sample:[...t][0]||"",match(s){return t.has(s)?s:Pr(s).find(n=>t.has(n))||""}}}var Mr={number:{maxWords:8,sample:"7",match(e){let t=e.split(" "),a=Zn(t,0);return a&&a.next===t.length?e:""}},calculation:{maxWords:30,sample:"12 TIMES 12",match(e){let t=Bn(e);return t&&t.ops>0&&typeof t.value!="boolean"?e:""}}},Yn=new Set(["I","MY","ME","MINE","MYSELF"]),Rr=new Set(["YOU","YOUR","YOURS","YOURSELF"]),xt=e=>e.charCodeAt(0)===60,Fl=/^ZZSET([A-Z0-9_]+)ZZ$/,Fo=[],Kl=new Set("SO WELL OK AND BUT UM UH HMM OH AH ALSO ACTUALLY ANYWAY LOL HAHA HA HEH HEHE AW AWW OOH WOW LISTEN LOOK HONESTLY BASICALLY SORRY JUST THEN YES".split(" ")),Vl=new Set("THEN THOUGH ANYWAY ANYWAYS AGAIN EXACTLY PLEASE TOO ALREADY ACTUALLY MATE BUDDY DUDE BRO MAN PAL HUH EH RIGHT LOL HAHA THANKS".split(" ")),zl=new Set("ACTUALLY REALLY JUST EVEN BASICALLY LITERALLY HONESTLY TOTALLY SIMPLY".split(" ")),Un={IS:"ARE",ARE:"IS",DO:"DOES",DOES:"DO",HAS:"HAVE",HAVE:"HAS",WAS:"WERE",WERE:"WAS"},ql=[["TO","BE","HONEST"],["I","GUESS"],["I","SUPPOSE"],["I","THINK"],["BY","THE","WAY"],["AS","WELL"],["RIGHT","NOW"],["AT","THE","MOMENT"],["OR","NOT"],["OR","WHAT"],["FOR","ME"],["THANK","YOU"]];function jl(e){let t=0,a=e.length;for(;;){if(a-t>1&&Vl.has(e[a-1])){a--;continue}let r=ql.find(i=>a-t>i.length&&i.every((l,u)=>e[a-i.length+u]===l));if(r){a-=r.length;continue}if(a-t>1&&Kl.has(e[t])){t++;continue}break}let s=t===0&&a===e.length?e:e.slice(t,a),n=s.filter(r=>!zl.has(r));return n.length&&n.length<s.length?n:s}var $l=new Set("SAD BAD AWFUL TERRIBLE HORRIBLE TIRED EXHAUSTED EXHAUSTING ANNOYING ANNOYED ANGRY UPSET HATE HATED HATES WORST WORSE SICK ILL HURT HURTS PAIN PAINFUL LONELY ALONE DEPRESSED DEPRESSING STRESSED STRESSFUL WORRIED SCARED AFRAID BORING BORED HARD DIFFICULT TOUGH ROUGH BROKE LOST FAILED FAIL CRY CRYING CRIED DIED DEAD UNFAIR RUDE MEAN NERVOUS ANXIOUS FRUSTRATED FRUSTRATING DISAPPOINTED DISAPPOINTING SUCKS SUCKED UGH UNFORTUNATELY STRUGGLING STUCK MISERABLE UNHAPPY HEARTBROKEN DUMPED FIRED NIGHTMARE DISASTER MESS MISSED FORGOT RUINED DREADFUL GROSS NASTY STUPID DRAINING LOUSY".split(" ")),Xl=new Set("GOOD GREAT AWESOME AMAZING WONDERFUL FANTASTIC LOVE LOVED LOVELY HAPPY EXCITED EXCITING FUN NICE BEST BEAUTIFUL BRILLIANT EXCELLENT GLAD PROUD WON WIN PASSED PERFECT DELICIOUS ENJOY ENJOYED COOL SWEET YAY FINALLY PROMOTED ENGAGED HOLIDAY VACATION PARTY RELAXING RELAXED THRILLED INCREDIBLE LUCKY GORGEOUS TASTY YUM YUMMY CELEBRATING".split(" "));function Jl(e){let t=0;return e.forEach((a,s)=>{let n=e[s-1]==="NOT"||e[s-1]==="NO"||e[s-1]==="NEVER"||e[s-2]==="NOT";$l.has(a)?t+=n?1:-1:Xl.has(a)&&(t+=n?-1:1)}),t>0?"positive":t<0?"negative":"neutral"}var xl=new Set("WHO WHAT WHERE WHEN WHY HOW WHICH WHOSE DO DOES DID CAN COULD WILL WOULD SHOULD IS ARE AM WAS WERE HAVE HAS ANY".split(" ")),Ql=/ (I NEED|I WANT|I WOULD LIKE|I AM LOOKING FOR|I CANNOT|I COULD NOT|HOW DO I|HOW CAN I|CAN YOU HELP|PLEASE HELP|HELP ME|HELP WITH|PROBLEM|ISSUE|ERROR|BROKEN|NOT WORKING|DOES NOT WORK|LOCKED|COMPLAINT|MY (?:ORDER|ACCOUNT|ADDRESS|DELIVERY|PAYMENT|CARD|SUBSCRIPTION|BOOKING|PASSWORD|LOGIN|INVOICE|PARCEL|PACKAGE|REFUND|TICKET|APPOINTMENT|RESERVATION|PURCHASE)) /;function Zl(e){let t=st(e,!1);return/^[A-Z]{4,}$/.test(t)&&(!/[AEIOUY]/.test(t)||/[BCDFGHJKLMNPQRSTVWXZ]{6,}/.test(t))?"gibberish":Ql.test(` ${t} `)?"request":/\?\s*$/.test(String(e))||xl.has(t.split(" ")[0])?"question":"statement"}function Gr(e){if(!e||e.type==="text")return"";let t=Object.entries(e.attrs||{}).map(([a,s])=>` ${a}="${s}"`).join("");return`<${e.tag}${t}>${(e.children||[]).map(Gr).join("")}`}function Wt(e){return e?e.type==="text"?e.value:(e.children||[]).map(Wt).join(""):""}function va(e,t,a=0,s=0,n=[],r=null){if(a===e.length&&s===t.length)return n;if(a>=e.length)return null;let i=e[a];if(i==="#"||i==="^"){for(let u=s;u<=t.length;u++){let h=t.slice(s,u).join(" "),c=va(e,t,a+1,u,[...n,h],r);if(c)return c}return null}if(i==="_"||i==="*"){if(s>=t.length)return null;for(let u=s+1;u<=t.length;u++){let h=t.slice(s,u).join(" "),c=va(e,t,a+1,u,[...n,h],r);if(c)return c}return null}if(s>=t.length)return null;if(xt(i)){let u=r?r(i.slice(1,-1)):null;if(!u)return null;for(let h=Math.min(t.length,s+u.maxWords);h>s;h--){let c=u.match(t.slice(s,h).join(" "));if(!c)continue;let o=va(e,t,a+1,h,[...n,c],r);if(o)return o}return null}return(i.startsWith("$")?i.slice(1):i)===t[s]?va(e,t,a+1,s+1,n,r):null}var Va=new Set(["*","_","#","^"]);function ec(e){let t=0,a=0;for(let r of e.patTokens)r.startsWith("$")?t=t*8+7:r==="#"?t=t*8+6:r==="_"?t=t*8+5:r==="^"?t=t*8+2:r==="*"?t=t*8+1:xt(r)?t=t*8+3:t=t*8+4,xt(r)?a+=.5:Va.has(r)||(a+=1);let s=e.topic!=="*"?1e12:0,n=e.that!=="*"?1e9:0;return s+n+a*1e6+t}var _r=new Set("A AN THE IS ARE AM BE DO DOES DID YOU YOUR I ME MY WE OUR IT ITS TO OF IN ON AT FOR AND OR SO WHAT WHEN WHERE WHO HOW WHY CAN COULD WOULD WILL SHOULD PLEASE TELL HAVE HAS THAT THIS THERE ANY SOME WITH ABOUT".split(" ")),Wr=new Set([..._r].concat("GET GOT NEED WANT KNOW MUCH MANY LONG TAKE MAKE GO GOING JUST REALLY VERY ALSO TOO NOW THEN THAN FROM BY AS IF BUT NOT NO YES OK HI HELLO HEY THANK THANKS MORE MOST ALL EACH EVERY ANYTHING SOMETHING THING STUFF WAY KIND SORT LOT BIT GIVE SHOW SEE LOOK USE BEEN WAS WERE MIGHT MAY MUST LET HERE WHICH THEY THEM THEIR HE SHE HIS HER US ONE GOOD GREAT NEW RIGHT SURE QUESTION WONDER ASK SAY OUT UP DOWN OFF INTO OVER AGAIN STILL YET EVER NEVER ALWAYS TODAY LIKE DOING DONE HAD BEING DOE ACTUALLY MAYBE QUICK".split(" ")));function Qt(e){let t=e;if(t.length<=3)return t;let a=(s,n,r="")=>t.endsWith(s)&&t.length-s.length>=n?(t=t.slice(0,t.length-s.length)+r,!0):!1;return!a("IES",2,"Y")&&!/(SS|US|IS)$/.test(t)&&a("S",3),a("ION",4)||a("MENT",3)||a("ING",3)||a("ED",4)||a("LY",4),t.length>5&&a("Y",4),t.length>6&&a("ER",4),t.length>4&&t[t.length-1]===t[t.length-2]&&!/[AEIOU]/.test(t[t.length-1])&&(t=t.slice(0,-1)),t.length>4&&a("E",3),t}var tc={price:"price prices pricing cost costs fee fees charge charges rate rates expensive cheap affordable quote tariff",shipping:"ship ships shipping shipped shipment delivery deliver delivered delivering postage freight courier dispatch parcel arrive arrives arrival",returns:"return returns returning refund refunds refunded exchange exchanges reimburse reimbursement",hours:"hours open opening opens close closes closing closed shut shuts schedule",contact:"contact contacting reach message enquiry inquiry enquire inquire",phone:"phone telephone call calling ring mobile",talk:"talk talking speak speaking chat chatting",email:"email emails emailing mail",location:"location located locations address where directions based office offices store stores shop shops branch branches showroom",buy:"buy buying bought purchase purchasing order ordering orders checkout",discount:"discount discounts coupon coupons promo promotion promotions sale sales deal deals voucher vouchers offer offers",account:"account accounts login signin signup register registration password profile",cancel:"cancel cancelling canceling cancellation cancelled unsubscribe terminate",payment:"pay paying paid payment payments card cards paypal invoice invoices billing bill visa mastercard",trial:"trial trials demo demos sample samples preview",support:"support help assist assistance helpdesk troubleshoot troubleshooting",warranty:"warranty warranties guarantee guaranteed guarantees",tracking:"track tracking tracked status",install:"embed embedding install installing installation integrate integration setup plugin widget",download:"download downloads downloading export exporting",docs:"docs documentation guide guides manual tutorial tutorials instructions",about:"about company business team story mission history",security:"safe safety secure security privacy private gdpr",jobs:"job jobs career careers hiring vacancy vacancies employment recruit recruiting",size:"size sizes sizing fit fits measurement measurements",features:"feature features function functions capability capabilities",stock:"stock available availability inventory"},xo=new Map,ac=new Map;for(let[e,t]of Object.entries(tc)){let a=t.toUpperCase().split(" ");ac.set(e,a);for(let s of a)xo.has(Qt(s))||xo.set(Qt(s),e)}var oc=[[["MONEY","BACK"],"REFUND"],[["GET","IN","TOUCH"],"CONTACT"],[["LOG","IN"],"LOGIN"],[["SIGN","IN"],"LOGIN"],[["SIGN","UP"],"REGISTER"],[["SET","UP"],"SETUP"],[["SEND","BACK"],"RETURN"],[["HOW","FAR"],"LOCATION"],[["IN","STOCK"],"AVAILABLE"],[["OPENING","TIMES"],"HOURS"],[["ON","MY","SITE"],"EMBED"],[["ON","MY","WEBSITE"],"EMBED"],[["ON","MY","PAGE"],"EMBED"],[["TO","MY","SITE"],"EMBED"],[["TO","MY","WEBSITE"],"EMBED"],[["HOW","MUCH"],"PRICE",["IS","DOES","DO","ARE","FOR","WOULD","WILL","IT","THAT","THIS"]]];function nc(e){let t=e;for(let[a,s,n]of oc)for(let r=0;r+a.length<=t.length;r++){if(!a.every((l,u)=>t[r+u]===l))continue;let i=t[r+a.length];n&&i!==void 0&&!n.includes(i)||(t=[...t.slice(0,r),s,...t.slice(r+a.length)])}return t}function Jt(e){if(Wr.has(e))return"";let t=Qt(e);if(t.length<2||Wr.has(t))return"";let a=xo.get(t);return a?`@${a}`:t}function sc(e){let t=e.join(" ").toLowerCase();return t?t[0].toUpperCase()+t.slice(1):""}var rc=new Set("star thatstar topicstar bot get set think srai sr random li condition uppercase lowercase formal sentence person person2 date time size version input that request response br emote gesture reply button chip suggest oob chips map calc explode count daysuntil fallback try name value text postback persona showcase tour stop".split(" ")),kr="";function Lr(e,t,a){if(Math.abs(e.length-t.length)>a)return a+1;let s=e.length+1,n=t.length+1,r=null,i=Array.from({length:n},(l,u)=>u);for(let l=1;l<s;l++){let u=[l],h=l;for(let c=1;c<n;c++){let o=e[l-1]===t[c-1]?0:1,d=Math.min(i[c]+1,u[c-1]+1,i[c-1]+o);r&&l>1&&c>1&&e[l-1]===t[c-2]&&e[l-2]===t[c-1]&&(d=Math.min(d,r[c-2]+1)),u[c]=d,d<h&&(h=d)}if(h>a)return a+1;r=i,i=u}return i[n-1]}var ic=new Set("AND OR WHAT ABOUT HOW IS ARE THERE ANY DO YOU HAVE GOT A AN THE ALSO TOO THEN PLEASE FOR OF IN WITH".split(" ")),lc=new Set(["IT","THEY","THEM","THAT","THOSE","THIS","THESE","ONE","THERE"]);function vr(e,t){for(let a=Math.min(e.maxWords,t.length);a>=1;a--)for(let s=0;s+a<=t.length;s++){let n=e.match(t.slice(s,s+a).join(" "));if(n)return{member:n,rest:[...t.slice(0,s),...t.slice(s+a)]}}return null}function cc(e){let t=e.category;return t.layer!=="base"||t.firm||t.literalOnly||t.that==="*"&&t.topic==="*"?!1:e.stars.some(a=>a.split(" ").some(s=>s&&Jt(s)!==""))}var hc=e=>e.layer==="custom"&&(e.keywordIdeas.size>0||!e.patTokens.some(t=>t==="*"||t==="_")),Cn=e=>e.layer==="custom"||e.requires.length>0;function Ko(e){return String(e||"").trim().toLowerCase().replace(/\s+/g," ")}var F,Vo,Br,Fn,za,zo,mo,qo,fo,Kn,jo,$o,Vn,Xo,pt,Fr,zn,Kr,qn,go,Vr,zr,qr,jr,Eo,jn,Be,$n,ja=class{constructor(t={}){fa(this,F);this.botProps={name:"Aria",role:"Website Companion",company:"bot.computer",website:"https://bot.computer",...t.botProps||{}},this.vars=new Map([["topic","*"]]),this.layers={custom:[],base:[]},this.categories=[],this.vocabulary=new Set,this.quickChips=[],this.xmlBotProps={},this.lastBotThat="",this.history=[],this.fallbackStreak=0,this._randomMemory=new WeakMap,this._defs={custom:{sets:new Map,maps:new Map},base:{sets:new Map,maps:new Map}},this._followups={},this._justVaried=!1,this._resolvingEntity=!1,this._setLookup=a=>_(this,F,za).call(this,a),this._sources={custom:"",base:""},this._idf=new Map,this._answerIds=new Map,this.persona=null,this._personaConfig=null,this._personaXml=null,this._personaSays=new Map,this._personaMemory={},this.random=typeof t.random=="function"?t.random:Math.random,t.baseXml&&this.loadBaseXML(t.baseXml),t.xml&&this.loadXML(t.xml),t.persona&&this.setPersona(t.persona)}setPersona(t){return this._personaConfig=La(t),_(this,F,Vo).call(this),this.persona}setBotProps(t){Object.assign(this.botProps,t||{});try{if(this._sources.base){let a=_(this,F,Fn).call(this,this._sources.base);this.layers.base=a.categories,this._defs.base={sets:a.sets,maps:a.maps}}if(this._sources.custom){let a=_(this,F,jo).call(this,this._sources.custom,"custom");this.layers.custom=a.categories,this._defs.custom={sets:a.sets,maps:a.maps},this.quickChips=a.quickChips,this.xmlBotProps=a.xmlBotProps,this._personaXml=a.persona,_(this,F,Vo).call(this)}_(this,F,$o).call(this)}catch{}}sampleStars(t){let a=[];for(let s of t.patTokens)s==="*"||s==="_"?a.push("\u2026"):s==="#"||s==="^"?a.push(""):xt(s)&&a.push(_(this,F,za).call(this,s.slice(1,-1))?.sample||"\u2026");return a}samplePhrase(t){let a=[];for(let s of t.patTokens)if(s==="*"||s==="_")a.push("something");else{if(s==="#"||s==="^")continue;if(xt(s)){let n=_(this,F,za).call(this,s.slice(1,-1));if(!n||!n.sample)return"";a.push(n.sample)}else a.push(s.replace(/^\$/,""))}return a.join(" ").toLowerCase()}previewTemplate(t,a=[]){let s=n=>{if(n.type==="text")return n.value;let r=()=>(n.children||[]).map(s).join("");switch(n.tag){case"star":{let i=a[Math.max(1,parseInt(n.attrs.index||"1",10))-1];return i===void 0?"\u2026":i.toLowerCase()}case"map":{let i=_(this,F,zo).call(this,(n.attrs.name||"").toLowerCase()),l=st(r(),!1);return i&&i.entries.get(l)||"\u2026"}case"srai":return`\u2192 ${r().toLowerCase()}`;case"bot":{let i=(n.attrs.name||"").toLowerCase();return String(this.botProps[i]||this.xmlBotProps?.[i]||"\u2026")}case"random":case"condition":{let i=(n.children||[]).find(l=>l.type==="element"&&l.tag==="li");return i?s(i):r()}case"tour":{let i=vn(n)[0];return i?" "+i.children.map(s).join(""):""}case"stop":case"think":case"emote":case"gesture":case"showcase":case"reply":case"button":case"chip":case"chips":case"suggest":case"oob":return"";case"thatstar":case"topicstar":case"get":case"input":case"that":case"request":case"response":case"sr":case"try":case"date":case"time":case"calc":case"count":case"daysuntil":return"\u2026";case"fallback":case"name":case"value":return"";case"br":return" ";default:return r()}};return Zt(s(t)).replace(/\s+/g," ").replace(/\s+([,.!?;:])/g,"$1").trim()}lint(t=12){let a=[],s=(h,c)=>{a.length<t&&!a.some(o=>o.line===h&&o.message===c)&&a.push({line:h,message:c})},n={activeTopic:"*",activeTopicWords:["*"],lastThatWords:[]},r=new Map,i=new Set,l=(h,c)=>{for(let o of h.matchAll(/\[([^\]\n]{1,60})\]/g)){let d=o[1].trim();if(!(!/^[a-zA-Z_/]/.test(d)||/(^|[,\s])\/?sing\b/i.test(d)))for(let p of d.split(/[,\s]+/).filter(Boolean)){let m=p.split("=")[0].toLowerCase();if(Ur(p)||_n(p)||Gn.has(m)||Object.prototype.hasOwnProperty.call(Pn,m)||p.includes("="))continue;let f=[...Yr,...Jn].find(g=>Lr(g,m.replace(/[-_]/g,""),2)<=(m.length>4?2:1));s(c,`[${p}] is not an action or voice style, so it is left out.${f?` Did you mean [${f}]?`:""}`)}}},u=(h,c,o)=>{if(h.type==="text"){l(h.value,c);return}let d=h.line||c;if(!rc.has(h.tag))s(d,`<${h.tag}> is not a tag this engine supports. Its contents are used as plain text.`);else if(h.tag==="tour")vn(h).length||s(d,"<tour> needs at least one <stop> with a valid target."),h.children.some(p=>p.type==="element"?p.tag!=="stop":p.value.trim())&&s(d,"Put each tour explanation and its gestures inside a <stop>.");else if(h.tag==="stop")o!=="tour"&&s(d,"<stop> belongs directly inside a <tour>."),qa(h.attrs.target)||s(d,'<stop> needs a literal target such as "pricing". Use a letter followed by letters, digits, underscores or hyphens, up to 64 characters total.');else if(h.tag==="showcase")qa(h.attrs.target)?h.children.some(p=>p.type==="element"||p.value.trim())&&s(d,"Only the target attribute of <showcase> is used. Put speech and gestures beside the tag."):s(d,'<showcase> needs a target such as "pricing". Start with a letter and use up to 64 letters, digits, underscores or hyphens.');else if(h.tag==="bot"){let p=(h.attrs.name||"").toLowerCase();p&&!String(this.botProps[p]||this.xmlBotProps?.[p]||"").trim()&&s(d,`<bot name="${p}"/> has no value yet, so nothing is said there.`)}else if(h.tag==="srai"&&(h.children||[]).every(p=>p.type==="text")){let p=st(Wt(h),!1),m=p.split(" ");if(p&&!_(this,F,pt).call(this,m,!1,n)&&!_(this,F,pt).call(this,m,!1,n,!0)){let f=Wt(h).replace(/\s+/g," ").trim();s(d,`<srai>${f}</srai> does not lead to any rule, so this answer falls through to the fallback.`)}}h.tag==="map"&&h.attrs.name&&!_(this,F,zo).call(this,h.attrs.name.toLowerCase())&&s(d,`The map "${h.attrs.name}" is not defined, so nothing is looked up there.`);for(let p of h.children||[])u(p,d,h.tag)};for(let h of this.layers.custom){for(let d of h.sets)_(this,F,za).call(this,d)||s(h.line,`The set "${d}" is not defined, so the pattern "${h.pattern}" can never match.`);let c=`${h.pattern}${h.that}${h.topic}`,o=r.get(c);if(o&&o.template!==h.template?s(h.line,`The pattern "${h.pattern}" is already used on line ${o.line}. Only one of them can answer.`):o||r.set(c,h),!i.has(h.template)){i.add(h.template);for(let d of h.template.children||[])u(d,h.template.line||h.line)}}return a}warmUp(){for(let t of["hello there","what are your fees for postage please","xyzzy plugh frobnicate","i like hiking a lot"])try{this.resolve(t)}catch{}}exportSession(){let{frame:t,entity:a,result:s}=this._followups;return{vars:[...this.vars.entries()],lastBotThat:this.lastBotThat,history:this.history.slice(-12),fallbackStreak:this.fallbackStreak,followups:{frame:t?{...t,stars:[...t.stars]}:null,entity:a?{...a}:null,result:s?{...s}:null,justVaried:this._justVaried}}}importSession(t){if(!(!t||typeof t!="object"))try{this.resetSession(),Array.isArray(t.vars)&&(this.vars=new Map(t.vars.filter(l=>Array.isArray(l)&&l.length===2))),this.vars.has("topic")||this.vars.set("topic","*"),typeof t.lastBotThat=="string"&&(this.lastBotThat=t.lastBotThat),Array.isArray(t.history)&&(this.history=t.history.slice(-12).filter(l=>typeof l?.user=="string"&&typeof l?.bot=="string")),this.fallbackStreak=Number(t.fallbackStreak)||0;let{frame:a,entity:s,result:n,justVaried:r}=t.followups||{},i=(l,u)=>Number.isInteger(l?.remaining)&&l.remaining>=0&&l.remaining<=u;i(a,2)&&(a.layer==="custom"||a.layer==="base")&&typeof a.pattern=="string"&&Array.isArray(a.stars)&&a.stars.every(l=>typeof l=="string")&&(this._followups.frame={pattern:a.pattern,layer:a.layer,stars:[...a.stars],remaining:a.remaining}),i(s,3)&&typeof s.phrase=="string"&&(this._followups.entity={phrase:s.phrase,remaining:s.remaining}),i(n,3)&&typeof n.value=="string"&&n.value.trim()&&Number.isFinite(Number(n.value))&&(this._followups.result={value:n.value,remaining:n.remaining}),this._justVaried=r===!0}catch{this.resetSession()}}resetSession(){this._followups={},this._justVaried=!1,this.vars.clear(),this.vars.set("topic","*"),this.lastBotThat="",this.history=[],this.fallbackStreak=0}loadXML(t){let a=_(this,F,jo).call(this,t,"custom");return this._sources.custom=String(t||""),this.layers.custom=a.categories,this._defs.custom={sets:a.sets,maps:a.maps},this.quickChips=a.quickChips,this.xmlBotProps=a.xmlBotProps,this._personaXml=a.persona,_(this,F,Vo).call(this),_(this,F,$o).call(this),{valid:!0,categories:a.categories.length,quickChips:a.quickChips,botProps:{...a.xmlBotProps,...this.botProps}}}loadBaseXML(t){let a=t?_(this,F,Fn).call(this,String(t)):{categories:[],sets:new Map,maps:new Map};return this.layers.base=a.categories,this._defs.base={sets:a.sets,maps:a.maps},this._sources.base=String(t||""),_(this,F,$o).call(this),{valid:!0,categories:this.layers.base.length}}resolve(t){let a=st(t,!1);if(!a)return null;let s=_(this,F,zr).call(this,a.split(" ")).map(W=>_(this,F,Fr).call(this,W)).flatMap(W=>Ft(Jo,W)?Jo[W].split(" "):[W]),n=_(this,F,Xo).call(this),r=W=>W.layer==="custom"||W.literalOnly||W.firm||W.sets.length===W.patTokens.length||W.that!=="*"||W.topic!=="*",i=W=>{let C=_(this,F,pt).call(this,W,!1,n),U=null;return C&&cc(C)&&(U=C,C=_(this,F,pt).call(this,W,!1,n,!1,!1,!0)),{hit:C,followUp:U}},{hit:l,followUp:u}=i(s);if(l&&l.category.layer==="base"&&!l.category.firm&&l.category.that==="*"&&l.category.topic==="*"){let W=_(this,F,pt).call(this,s,!1,n,!1,!0,!1,hc);if(W)return{...W,kind:"exact"}}if(l&&r(l.category))return{...l,kind:"exact"};let h=jl(s);if(h!==s){let W=i(h);if(W.hit&&r(W.hit.category))return{...W.hit,kind:"exact"};W.hit&&(s=h,l=W.hit,u=W.followUp||u)}let c=null;if(l&&(c=l,l=_(this,F,pt).call(this,s,!1,n,!1,!0),l))return{...l,kind:"exact"};let o=!!(c||u),d=nc(s);if(l=(d!==s?_(this,F,pt).call(this,d,!1,n,!1,o):null)||_(this,F,qn).call(this,d,n,o),l)return{...l,kind:"synonym"};if(s.some(W=>Ft(Un,W))&&(l=_(this,F,pt).call(this,s.map(W=>Ft(Un,W)?Un[W]:W),!1,n,!1,o),l))return{...l,kind:"synonym"};let p=_(this,F,zn).call(this,d),m=d!==s?_(this,F,zn).call(this,s):null;for(let W of[m,p])if(W&&(l=_(this,F,pt).call(this,W,!1,n,!1,o)||_(this,F,qn).call(this,W,n,o),l))return{...l,kind:"typo"};let f=p||d;if(l=_(this,F,Kr).call(this,f,n,o,p?.75:.6),l)return{...l,kind:"loose"};let g=_(this,F,Vr).call(this,f);if(g.hit)return{...g.hit,kind:"meaning",also:g.also?{...g.also,kind:"meaning"}:null};if(c)return{...c,kind:"exact"};if(u)return{...u,kind:"exact"};let E=this._followups.frame;if(E&&!this._resolvingEntity&&s.length<=6&&!s.some(W=>Yn.has(W))){let W=this.layers[E.layer].find($=>$.pattern===E.pattern&&$.continuable&&$.sets.length===1&&(!$.requires.length||_(this,F,fo).call(this,$.requires))),C=W&&_(this,F,za).call(this,W.sets[0]),U=C&&vr(C,s);if(U&&U.rest.every($=>ic.has($))){let $=W.patTokens.filter(ee=>Va.has(ee)||xt(ee));if(E.stars.length===$.length){let ee=[...E.stars];return ee[$.findIndex(xt)]=U.member,{category:W,stars:ee,thatStars:[],topicStars:[],kind:"followup"}}}}let T=this._followups.result;if(T&&!this._resolvingEntity){let W=s.findIndex(U=>U==="THAT"||U==="IT"),C=W<0&&Gl.has(h[0]);if(W>=0||C){let U=C?`${T.value} ${h.join(" ")}`:[...s.slice(0,W),String(T.value),...s.slice(W+1)].join(" "),$=Bn(U);if($&&$.ops>0){this._resolvingEntity=!0;try{let ee=this.resolve(U);if(ee&&ee.kind!=="fallback")return{...ee,kind:"followup"}}finally{this._resolvingEntity=!1}}}}let R=this._followups.entity;if(R&&!this._resolvingEntity){let W=s.findIndex(C=>lc.has(C));if(W>=0){this._resolvingEntity=!0;try{let C=this.resolve([...s.slice(0,W),R.phrase,...s.slice(W+1)].join(" "));if(C&&C.kind!=="fallback"&&C.kind!=="chat"&&(Cn(C.category)||C.category.sets.length>0))return{...C,kind:"followup"}}finally{this._resolvingEntity=!1}}}return l=(h!==s?_(this,F,pt).call(this,h,!1,n,!0):null)||_(this,F,pt).call(this,s,!1,n,!0)||(d!==s?_(this,F,pt).call(this,d,!1,n,!0):null)||(p?_(this,F,pt).call(this,p,!1,n,!0):null),l?{...l,kind:"chat"}:(l=_(this,F,pt).call(this,s,!0,n),l?{...l,kind:"fallback",related:g.related}:null)}findMatch(t){let a=st(t,!1);return a?_(this,F,pt).call(this,a.split(" "),!0):null}reply(t){let a=String(t||"").trim();if(!a)return{speechText:"",displayText:"",chips:this.quickChips.slice(0,4),emote:null,showcase:"",tour:[],cues:[],cueWords:0,matchedPattern:null,matchedLayer:null,matchKind:"none"};let s=[],n=br(a),r=n.length>1&&Nl.has(st(n[0],!1)),i=r?1:0,l=(w,Y,z)=>Y&&Y.kind!=="fallback"&&!s.some(ae=>ae.hit.category===Y.category)?(s.push({text:w,hit:Y,inputIndex:z}),!0):!1;for(let w=i;w<Math.min(n.length,i+4);w++){let Y=r&&w===i?`${n[0].replace(/[.!?]+$/,"")} ${n[w]}`:n[w],z=Y.split(/\s+(?:and|&|plus|also|but)\s+/i);if(z.length===2){let v=this.resolve(Y),N=v?.category.patTokens;if(v?.kind==="exact"&&N.some(te=>["AND","PLUS","ALSO","BUT"].includes(te))&&!N.some(te=>Va.has(te))){l(Y,v,w);continue}let[K,x]=z.map(te=>this.resolve(te)),q=te=>te&&te.kind!=="fallback"&&!te.category.isCatchAll;if(q(K)&&q(x)&&_(this,F,go).call(this,K.category)!==_(this,F,go).call(this,x.category)){l(z[0],K,w),l(z[1],x,w);continue}}let ae=this.resolve(Y);l(Y,ae,w),ae&&ae.also&&l(Y,ae.also,w)}let u=!1,h=[];if(!s.length){let w=this.resolve(a);w&&s.push({text:a,hit:w,inputIndex:n.length-1}),u=!w||w.kind==="fallback",h=w&&w.related||[]}this.vars.set("didyoumean",h.length?"yes":"");let c=this.fallbackStreak;this.fallbackStreak=u?this.fallbackStreak+1:0,_(this,F,qr).call(this,a);let o={chips:[],emote:null,showcase:"",tour:null,streakBefore:c,inputs:n},d=[];for(let w of s.slice(0,3)){o.inputIndex=w.inputIndex;let Y=_(this,F,Eo).call(this,w.hit,w.text,0,o).replace(/\s+/g," ").trim();Y&&d.push(Y)}let p=s.length===1&&s[0].hit.kind!=="fallback"&&o.answeredBy||s[0]?.hit||null;(p&&p.kind==="fallback"||o.fellBack)&&(u=!0),o.related&&o.related.length&&(h=o.related);let m=u?"":o.showcase,f=u?[]:o.tour||[];f[0]?.text&&d.push(f[0].text);let g=d.length||m||f.length?d.join(" "):`I'm not sure about that yet, but I'm happy to help with questions about ${this.botProps.company||"our site"}!`,E=String(this.vars.get("voicestyle")||"").trim().toLowerCase(),T=f.length?g:_(this,F,jr).call(this,g,{isFallback:u,first:p,plans:s,sideEffects:o,style:E}),R=w=>{let Y=Oo(w&&E&&Gn.has(E)?`[${E}] ${w}`:w);return{speechText:Y.speechText,displayText:Zt(w),cues:Y.cues,cueWords:Y.wordCount}},W=R(T),C=f.map((w,Y)=>({target:w.target,...Y===0?W:R(w.text)})),U=Zt(g),$=Sr(U);this.lastBotThat=$[$.length-1]||U,this.history.push({user:a,bot:U}),this.history.length>50&&this.history.shift();for(let[w,Y]of Object.entries(this._followups))Y.remaining===0?delete this._followups[w]:Y.remaining--;!u&&p&&p.category.varies&&!s.some(w=>w.hit.category.replaysLastAsk||w.hit.category.that!=="*")&&this.vars.set("lastask",a);let ee=st(a,!1).split(" "),me=[...[...this._defs.base.maps.values()].map(w=>w.keys),...this._defs.custom.sets.values(),...[...this._defs.custom.maps.values()].map(w=>w.keys)];for(let w of me){let Y=vr(w,ee);Y&&(this._followups.entity={phrase:Y.member,remaining:3})}o.calcValue!==void 0&&(this._followups.result={value:o.calcValue,remaining:3}),this._justVaried=!!(!u&&p&&p.category.varies),!u&&p&&p.category.continuable&&p.category.sets.length===1&&p.stars&&(this._followups.frame={layer:p.category.layer,pattern:p.category.pattern,stars:[...p.stars],remaining:2});let P=new Set,k=o.chips.filter(w=>!P.has(w.label)&&P.add(w.label)).slice(0,5),O=k;if(u){let w=k.length?k:this.quickChips.map(z=>({label:z,query:z})),Y=new Set(h.map(z=>z.label.toLowerCase()));O=[...h,...w.filter(z=>!Y.has(z.label.toLowerCase()))].slice(0,4)}let b=W.cues.find(w=>w.type==="action");return{...W,chips:O,emote:b?b.name:null,showcase:m,tour:C,matchedPattern:p?p.category.pattern:null,matchedLayer:p?p.category.layer:null,matchKind:o.fellBack?"fallback":p?p.kind:"none"}}};F=new WeakSet,Vo=function(){let t=this._personaXml,a=t&&t.fields.id&&this._personaConfig&&t.fields.id!==this._personaConfig.id?{}:this._personaConfig||{};if(this.persona=t?La({...a,...t.fields}):this._personaConfig,this._personaSays=new Map,this._personaMemory={},!!this.persona){for(let[s,n]of Object.entries(mr(this.persona))){let r=_(this,F,Br).call(this,n);r&&this._personaSays.set(s,r)}if(t)for(let[s,n]of Object.entries(t.says))this._personaSays.set(s,{type:"element",tag:"random",attrs:{},children:n})}},Br=function(t){let a=n=>`<random>${n.map(r=>`<li>${r}</li>`).join("")}</random>`,s=n=>Ir(n).children.find(r=>r.type==="element"&&r.tag==="random")||null;try{return s(a(t.map(Ln)))}catch{try{return s(a(t.map(n=>Ln(Il(n)))))}catch{return null}}},Fn=function(t){let a=r=>String(this.botProps[r]??"").trim(),s=Fo.find(r=>r.xml===t&&Object.entries(r.props).every(([i,l])=>a(i)===l));if(s)return s.parsed;let n=_(this,F,jo).call(this,t,"base");return Fo.unshift({xml:t,props:n.patternProps,parsed:n}),Fo.length>4&&(Fo.length=4),n},za=function(t){for(let a of[this._defs.custom,this._defs.base]){let s=a.sets.get(t);if(s)return s;let n=a.maps.get(t);if(n)return n.keys}return Ft(Mr,t)?Mr[t]:null},zo=function(t){return this._defs.custom.maps.get(t)||this._defs.base.maps.get(t)||null},mo=function(t,a,s){if(t.attrs&&t.attrs[a]!==void 0)return t.attrs[a];let n=(t.children||[]).find(r=>r.type==="element"&&r.tag===a);return n?_(this,F,Be).call(this,n.children,s).trim():void 0},qo=function(t,a){return(t.children||[]).filter(s=>!(s.type==="element"&&a.includes(s.tag)))},fo=function(t){return t.some(a=>String(this.botProps[a]||this.xmlBotProps?.[a]||"").trim()!=="")},Kn=function(t){if(t.type==="text")return t.value;if(t.tag==="bot"){let a=String(this.botProps[(t.attrs.name||"").toLowerCase()]??"").trim();return this._patternProps&&(this._patternProps[(t.attrs.name||"").toLowerCase()]=a),a?` ${a} `:kr}if(t.tag==="set"){let a=(t.attrs.name||Wt(t)).trim().toUpperCase().replace(/[^A-Z0-9_]+/g,"_");return a?` ZZSET${a}ZZ `:""}return(t.children||[]).map(a=>_(this,F,Kn).call(this,a)).join("")},jo=function(t,a){let s=Ir(t),n=s.children.find(p=>p.type==="element"&&p.tag==="aiml")||s,r=[],i=[],l={},u=new Map,h=new Map,c=null;this._patternProps={};let o=(p,m="*")=>{let f=[],g=null,E=null;for(let k of p.children||[])k.type==="element"&&(k.tag==="pattern"?f.push(k):k.tag==="that"?g=k:k.tag==="template"&&(E=k));if(!f.length||!E)return;let T=Gr(E),R=String(p.attrs.requires||"").split("|").map(k=>k.trim().toLowerCase()).filter(Boolean),W=new Set(st(Zt(Wt(E)),!1).split(" ").map(Jt).filter(Boolean).slice(0,60)),C=(E.children||[]).filter(k=>k.type!=="text"||k.value.trim()),U=C.length===1&&C[0].tag==="srai"&&(C[0].children||[]).every(k=>k.type==="text")?st(Wt(C[0]),!1):"",$=g&&st(Wt(g),!0)||"*",ee=$.split(" ").filter(Boolean),me=st(m,!0)||"*",P=me.split(" ").filter(Boolean);for(let k of f){let O=_(this,F,Kn).call(this,k),b=O.includes("|")?O.split("|"):[O];for(let w of b){if(w.includes(kr))continue;let Y=st(w,!0);if(!Y)continue;let z=Y.split(" ").filter(Boolean).map(N=>{let K=Fl.exec(N);return K?`<${K[1].toLowerCase()}>`:N}),ae=z.filter(N=>!Va.has(N)&&!xt(N)).map(N=>N.startsWith("$")?N.slice(1):N),v={pattern:z.join(" "),patTokens:z,sets:z.filter(xt).map(N=>N.slice(1,-1)),late:p.attrs.late==="true",firm:p.attrs.firm==="true",personaOff:p.attrs.persona==="off",varies:/<random\b/i.test(T),continuable:$==="*"&&me==="*"&&(/<map\b/i.test(T)||!/<think\b/i.test(T)),that:$,thatTokens:ee,topic:me,topicTokens:P,template:E,line:p.line||1,start:p.start??-1,layer:a,literals:ae,literalOnly:ae.length===z.length,replaysLastAsk:/<get name="lastask"/i.test(T),stems:ae.map(Qt),looseKeys:ae.map(N=>Jt(N)||Qt(N)),requires:R,keywordIdeas:new Set(ae.map(Jt).filter(Boolean)),answerIdeas:W,needsStar:/<(star|sr|thatstar|topicstar)\b/i.test(T),selfMatching:!z.some(N=>N==="*"||N==="_"||xt(N)),aliasOf:U,isCatchAll:z.every(N=>Va.has(N))&&$==="*"&&me==="*"};v.score=ec(v),r.push(v)}}};for(let p of n.children||[])if(p.type==="element"){if(p.tag==="bot"||p.tag==="property"||p.tag==="meta"){let m=p.attrs.name||p.attrs.key,f=p.attrs.value??Wt(p).trim();m&&f&&(m.toLowerCase()==="chip"||m.toLowerCase()==="suggest"?i.push(f):l[m.toLowerCase()]=f)}else if(p.tag==="chips"||p.tag==="suggestions"){for(let m of p.children||[])if(m.type==="element"){let f=Wt(m).trim();f&&i.push(f)}}else if(p.tag==="set"&&p.attrs.name){let m=(p.children||[]).filter(g=>g.type==="element").map(g=>Wt(g)),f=m.length?m:Wt(p).split(/[,;\n]+/);u.set(p.attrs.name.toLowerCase(),Nr(f))}else if(p.tag==="map"&&p.attrs.name){let m=new Map,f=(g,E)=>{let T=st(g,!1);T&&String(E).trim()&&m.set(T,String(E).trim())};for(let g of p.children||[])if(g.type==="element")f(g.attrs.key??g.attrs.name??"",Wt(g));else for(let E of g.value.split(/\n+/)){let T=E.search(/[:=]/);T>0&&f(E.slice(0,T),E.slice(T+1))}h.set(p.attrs.name.toLowerCase(),{entries:m,keys:Nr([...m.keys()])})}else if(p.tag==="persona")c=Ar(p,Wt);else if(p.tag==="category")o(p,"*");else if(p.tag==="topic"){let m=p.attrs.name||"*";for(let f of p.children||[])f.type==="element"&&f.tag==="category"&&o(f,m)}}let d=this._patternProps;return this._patternProps=null,{categories:r,quickChips:i,xmlBotProps:l,sets:u,maps:h,patternProps:d,persona:c}},$o=function(){this.categories=[...this.layers.custom,...this.layers.base].sort((i,l)=>l.score-i.score);let t=new Set;for(let i of this.categories){for(let l of i.literals)t.add(l);for(let l of i.thatTokens)Va.has(l)||t.add(l)}for(let i of[this._defs.custom,this._defs.base])for(let l of[...i.sets.values(),...[...i.maps.values()].map(u=>u.keys)])for(let u of l.phrases)for(let h of u.split(" "))t.add(h);this.vocabulary=t;let a=new Map;for(let i of t){let l=Jt(i);l&&(a.has(l)||a.set(l,[]),a.get(l).push(i))}this._wordsByIdea=a;let s=new Map,n=new Set;for(let i of this.categories)if(i.keywordIdeas.size){n.add(i.template);for(let l of i.keywordIdeas)s.has(l)||s.set(l,new Set),s.get(l).add(i.template)}let r=n.size;this._idf=new Map([...s].map(([i,l])=>[i,Math.log(1+r/(1+l.size))])),this._answerIds=new Map},Vn=function(t,a){let s=[];if(t.topic!=="*"&&(a.activeTopic==="*"||(s=va(t.topicTokens,a.activeTopicWords),!s)))return null;let n=[];return t.that!=="*"&&(!a.lastThatWords.length||(n=va(t.thatTokens,a.lastThatWords),!n))?null:{topicStars:s,thatStars:n}},Xo=function(){let t=st(this.vars.get("topic")||"*",!1)||"*",a=st(this.lastBotThat||"",!1);return{activeTopic:t,activeTopicWords:t==="*"?["*"]:t.split(" "),lastThatWords:a?a.split(" "):[]}},pt=function(t,a,s=_(this,F,Xo).call(this),n=!1,r=!1,i=!1,l=null){let u=new Set(t);for(let h of this.categories){if((h.isCatchAll?!a||n:h.late!==n)||r&&!Cn(h)||i&&(h.that!=="*"||h.topic!=="*")||l&&!l(h))continue;let c=!0;for(let p of h.literals)if(!u.has(p)){c=!1;break}if(!c||h.requires.length&&!_(this,F,fo).call(this,h.requires))continue;let o=_(this,F,Vn).call(this,h,s);if(!o)continue;let d=va(h.patTokens,t,0,0,[],this._setLookup);if(d)return{category:h,stars:d,thatStars:o.thatStars,topicStars:o.topicStars}}return null},Fr=function(t){if(!/([A-Z])\1\1/.test(t))return t;let a=t.match(/([A-Z])\1*/g)||[t],s=a.map((n,r)=>n.length>=3?r:-1).filter(n=>n>=0).slice(0,4);for(let n=0;n<1<<s.length;n++){let r=a.map((i,l)=>{let u=s.indexOf(l);return u<0?i.length>=3?i[0]:i:n>>u&1?i[0]+i[0]:i[0]}).join("");if(this.vocabulary.has(r))return r}return a.map(n=>n.length>=3?n[0]:n).join("")},zn=function(t){let a=!1,s=t.map(n=>{if(n.length<4||this.vocabulary.has(n)||/\d/.test(n)||xo.has(Qt(n))||this._wordsByIdea.has(Jt(n)))return n;let r=n.length>=8?2:1,i="",l=r+1,u=!1;for(let h of this.vocabulary){if(h[0]!==n[0]||h.length<3)continue;let c=Lr(n,h,r);c<l?(i=h,l=c,u=!1):c===l&&c<=r&&(u=!0)}return i&&!u?(a=!0,i):n});return a?s:null},Kr=function(t,a=_(this,F,Xo).call(this),s=!1,n=.6){let r=new Set(t.map(c=>Jt(c)||Qt(c))),i=[...new Set(t.map(Jt).filter(Boolean))],l=t.some(c=>Yn.has(c)),u=t.some(c=>Rr.has(c)),h=null;for(let c of this.categories){if(!c.literalOnly||c.late||c.stems.length<2||t.length>c.stems.length+2||!c.keywordIdeas.size||s&&!Cn(c)||c.requires.length&&!_(this,F,fo).call(this,c.requires)||i.some(R=>!c.keywordIdeas.has(R)))continue;let o=c.literals.some(R=>Yn.has(R)),d=c.literals.some(R=>Rr.has(R));if(l&&!o&&d||u&&!d&&o)continue;let p=0,m=0,f=0;for(let R=0;R<c.stems.length;R++){let W=r.has(c.looseKeys[R]);W&&p++,_r.has(c.stems[R])||(m++,W&&f++)}if(!m||f<m)continue;let g=p/c.stems.length;if(g<n)continue;let E=_(this,F,Vn).call(this,c,a);if(!E)continue;let T=f*10+g;(!h||T>h.quality)&&(h={quality:T,hit:{category:c,stars:[],thatStars:E.thatStars,topicStars:E.topicStars}})}return h?h.hit:null},qn=function(t,a,s=!1){let n=t.map(u=>{if(this.vocabulary.has(u))return null;let h=Jt(u),c=h?this._wordsByIdea.get(h):null;if(!c||!c.length)return null;let o=Qt(u);return[...c].sort((d,p)=>+(Qt(p)===o)-+(Qt(d)===o)).slice(0,8)}),r=n.map((u,h)=>u?h:-1).filter(u=>u>=0);if(!r.length)return null;let i=u=>{let h=t.map((c,o)=>n[o]?n[o][u[o]||0]:c);return _(this,F,pt).call(this,h,!1,a,!1,s)},l=i({});for(let u=0,h=0;!l&&u<r.length&&h<20;u++)for(let c=1;!l&&c<n[r[u]].length&&h<20;c++,h++)l=i({[r[u]]:c});return l},go=function(t){if(!t.aliasOf)return t.template;if(!this._answerIds.has(t.aliasOf)){this._answerIds.set(t.aliasOf,t.template);let a=_(this,F,pt).call(this,t.aliasOf.split(" "),!1,{activeTopic:"*",activeTopicWords:["*"],lastThatWords:[]});this._answerIds.set(t.aliasOf,a?_(this,F,go).call(this,a.category):t.template)}return this._answerIds.get(t.aliasOf)},Vr=function(t){let a=[...new Set(t.map(Jt).filter(Boolean))];if(!a.length)return{hit:null,related:[]};let s=3,n=a.map(d=>this._idf.get(d)??s),r=n.reduce((d,p)=>d+p,0),i=[];for(let d of this.categories){if(d.layer!=="custom"&&!d.requires.length||d.isCatchAll||d.that!=="*"||d.topic!=="*"||d.needsStar||!d.keywordIdeas.size||d.requires.length&&!_(this,F,fo).call(this,d.requires))continue;let p=0,m=0,f=0;if(a.forEach((E,T)=>{d.keywordIdeas.has(E)?(p+=n[T],m++,T<30&&(f|=1<<T)):d.answerIdeas.has(E)&&(p+=n[T]*.35)}),!m)continue;let g=(d.keywordIdeas.size-m)/d.keywordIdeas.size;i.push({cat:d,coverage:p/r-.3*g,hitMask:f,id:_(this,F,go).call(this,d)})}if(!i.length)return{hit:null,related:[]};i.sort((d,p)=>p.coverage-d.coverage||p.cat.score-d.cat.score);let l=[];for(let d of i)l.some(p=>p.id===d.id)||l.push(d);let[u,h]=l,c=l.filter(d=>d.coverage>=.3&&d.cat.selfMatching).slice(0,3).map(d=>({label:sc(d.cat.literals),query:d.cat.literals.join(" ").toLowerCase()})),o=d=>({category:d.cat,stars:[],thatStars:[],topicStars:[]});return h&&u.coverage>=.3&&h.coverage>=.3&&u.coverage+h.coverage>=.8&&!(u.hitMask&h.hitMask)?{hit:o(u),also:o(h),related:c}:u.coverage>=.55&&(!h||u.coverage-h.coverage>=.12)?{hit:o(u),related:c}:{hit:null,related:c}},zr=function(t){let a=st(this.botProps.name||"",!1).split(" ").filter(Boolean),s=a.length;if(!s||t.length<s)return t;let n=a.every((i,l)=>t[l]===i),r=a.every((i,l)=>t[t.length-s+l]===i);return t.length===s?n?["HELLO"]:t:n?t.slice(s):r?t.slice(0,-s):t},qr=function(t="",a=new Date){let s=a.getHours();this.vars.set("inputkind",Zl(t)),this.vars.set("justvaried",this._justVaried?"yes":""),this.vars.set("mood",Jl(st(t,!1).split(" "))),this.vars.set("daypart",s>=5&&s<12?"morning":s>=12&&s<17?"afternoon":"evening"),this.vars.set("dayname",a.toLocaleDateString("en-US",{weekday:"long"})),this.vars.set("fallbackstreak",String(this.fallbackStreak)),this.vars.set("suggestions",this.quickChips.length?"yes":""),this.vars.set("personality",this.persona?this.persona.id:""),this.vars.set("callsyou",this.persona?this.persona.petName:"");for(let[n,r]of Object.entries({...this.xmlBotProps,...this.botProps}))this.vars.set(`bot_${n}`,String(r||this.xmlBotProps?.[n]||"").trim())},jr=function(t,{isFallback:a,first:s,plans:n,sideEffects:r,style:i}){if(!this.persona||r.plain)return t;let l=s?s.category:null,u=n.some(c=>c.hit.category.that!=="*"||c.hit.category.topic!=="*"),h=a?"fallback":r.personaSaid?"says":u?"context":l&&(l.layer==="custom"||l.requires.length)?"answer":"chat";return yr(t,this.persona,{kind:h,gentle:this.vars.get("mood")==="negative"||!!(l&&l.firm),varied:!!(l&&l.varies),voicestyle:i,memory:this._personaMemory,rng:this.random})},Eo=function(t,a,s,n){t.category.personaOff&&n&&(n.plain=!0);let r={input:a,stars:t.stars,thatStars:t.thatStars,topicStars:t.topicStars,depth:s,sideEffects:n};return _(this,F,Be).call(this,t.category.template.children,r)},jn=function(t,a,s){if(a>22)return"";let n=this.resolve(t);return n?(s.answeredBy=n,n.kind==="fallback"&&!s.fellBack&&(s.fellBack=!0,this.fallbackStreak=(s.streakBefore||0)+1,this.vars.set("fallbackstreak",String(this.fallbackStreak)),s.related=n.related||[],this.vars.set("didyoumean",s.related.length?"yes":"")),_(this,F,Eo).call(this,n,t,a,s)):""},Be=function(t,a){let s="";for(let n of t||[])s+=_(this,F,$n).call(this,n,a);return s},$n=function(t,a){if(!t)return"";if(t.type==="text")return t.value;let s=t.tag,n=t.attrs||{};switch(s){case"star":{let r=Math.max(1,parseInt(n.index||"1",10))-1;return(a.stars[r]||"").toLowerCase().replace(/(\d) point (?=\d)/g,"$1.")}case"thatstar":{let r=Math.max(1,parseInt(n.index||"1",10))-1;return(a.thatStars[r]||"").toLowerCase()}case"topicstar":{let r=Math.max(1,parseInt(n.index||"1",10))-1;return(a.topicStars[r]||"").toLowerCase()}case"bot":{let r=(n.name||"").toLowerCase();return this.botProps[r]??this.xmlBotProps?.[r]??""}case"get":{let r=Ko(_(this,F,mo).call(this,t,"name",a)),i=this.vars.get(r);return i!==void 0&&i!==""?i:n.default??""}case"set":{let r=Ko(_(this,F,mo).call(this,t,"name",a)),i=_(this,F,Be).call(this,_(this,F,qo).call(this,t,["name"]),a).trim();return r&&this.vars.set(r,i),i}case"map":{let r=_(this,F,zo).call(this,String(_(this,F,mo).call(this,t,"name",a)||"").toLowerCase());if(!r)return n.default??"";let i=st(_(this,F,Be).call(this,_(this,F,qo).call(this,t,["name"]),a),!1),l=Pr(i).find(u=>r.entries.has(u));return r.entries.get(i)??(l?r.entries.get(l):void 0)??n.default??""}case"calc":{let r=Bn(_(this,F,Be).call(this,t.children,a));if(!r)return n.default??"";if(r.divideByZero)return"undefined";if(typeof r.value=="boolean")return String(r.value);let i=Bl(r.value,n.round);return a.sideEffects.calcValue=i,i}case"count":{let r=Zn(Dr(_(this,F,Be).call(this,t.children,a)),0);if(!r)return"";let i=Array.from({length:Math.max(1,Math.min(30,Math.round(r.value)))},(l,u)=>u+1);return n.down==="true"&&i.reverse(),i.join(", ")}case"explode":return[..._(this,F,Be).call(this,t.children,a).replace(/\s+/g,"")].join(n.sep??" ");case"daysuntil":{let r=new Date;if(r.setHours(0,0,0,0),n.weekday){let u=["sunday","monday","tuesday","wednesday","thursday","friday","saturday"].indexOf(n.weekday.toLowerCase());return u<0?"":String((u-r.getDay()+7)%7)}let i=/^(\d{1,2})-(\d{1,2})$/.exec((n.date||_(this,F,Be).call(this,t.children,a)).trim());if(!i)return"";let l=new Date(r.getFullYear(),Number(i[1])-1,Number(i[2]));return l<r&&l.setFullYear(r.getFullYear()+1),String(Math.round((l-r)/864e5))}case"fallback":{if(a.depth>20)return"";let r=a.sideEffects;r.fellBack||(r.fellBack=!0,this.fallbackStreak=(r.streakBefore||0)+1,this.vars.set("fallbackstreak",String(this.fallbackStreak)));let i=this.categories.find(u=>u.isCatchAll);if(!i)return"";let l={category:i,stars:[st(a.input,!1)],thatStars:[],topicStars:[]};return _(this,F,Eo).call(this,l,a.input,a.depth+1,r)}case"think":return _(this,F,Be).call(this,t.children,a),"";case"persona":{let r=this._personaSays.get(String(n.say||"").trim().toLowerCase());return r?(a.sideEffects&&(a.sideEffects.personaSaid=!0),_(this,F,$n).call(this,r,a)):_(this,F,Be).call(this,t.children,a)}case"srai":{let r=_(this,F,Be).call(this,t.children,a).trim();return r?_(this,F,jn).call(this,r,a.depth+1,a.sideEffects):""}case"try":{let r=_(this,F,Be).call(this,t.children,a).trim();if(!r||a.depth>20)return"";let i=this.resolve(r);return!i||i.kind==="fallback"?"":(a.sideEffects.answeredBy=i,_(this,F,Eo).call(this,i,r,a.depth+1,a.sideEffects))}case"sr":{let r=a.stars[0]||"";return r?_(this,F,jn).call(this,r,a.depth+1,a.sideEffects):""}case"random":{let r=(t.children||[]).filter(u=>u.type==="element"&&u.tag==="li");if(!r.length)return"";let i=this._randomMemory.get(t);if(!i||!i.left.length){let u=r.map((h,c)=>c);for(let h=u.length-1;h>0;h--){let c=Math.floor(this.random()*(h+1));[u[h],u[c]]=[u[c],u[h]]}i&&u.length>1&&u[0]===i.last&&u.push(u.shift()),i={left:u,last:i?i.last:-1},this._randomMemory.set(t,i)}let l=i.left.shift();return i.last=l,_(this,F,Be).call(this,r[l].children,a).trim()}case"condition":{let r=Ko(n.name),i=(this.vars.get(r)||"").trim().toLowerCase(),l=(h,c)=>c.trim()==="*"?h!=="":h===c.trim().toLowerCase();if(n.value!==void 0)return l(i,n.value)?_(this,F,Be).call(this,t.children,a):"";let u=(t.children||[]).filter(h=>h.type==="element"&&h.tag==="li");for(let h of u){let c=h.attrs.name!==void 0?Ko(h.attrs.name):r,o=(this.vars.get(c)||"").trim().toLowerCase(),d=_(this,F,mo).call(this,h,"value",a);if(d===void 0||l(o,d))return _(this,F,Be).call(this,_(this,F,qo).call(this,h,["value"]),a)}return""}case"uppercase":return _(this,F,Be).call(this,t.children,a).toUpperCase();case"lowercase":return _(this,F,Be).call(this,t.children,a).toLowerCase();case"formal":return _(this,F,Be).call(this,t.children,a).replace(/\b\w/g,r=>r.toUpperCase());case"sentence":{let r=_(this,F,Be).call(this,t.children,a).trim();return r?r[0].toUpperCase()+r.slice(1):""}case"person":case"person2":return Dl(_(this,F,Be).call(this,t.children,a));case"date":{let r=new Date;if(n.offset&&r.setDate(r.getDate()+(parseInt(n.offset,10)||0)),!n.format)return r.toLocaleDateString(void 0,{weekday:"long",month:"long",day:"numeric",year:"numeric"});let i=u=>String(u).padStart(2,"0"),l={A:r.toLocaleDateString("en-US",{weekday:"long"}),B:r.toLocaleDateString("en-US",{month:"long"}),d:String(r.getDate()),Y:String(r.getFullYear()),H:i(r.getHours()),I:String(r.getHours()%12||12),M:i(r.getMinutes()),p:r.getHours()<12?"AM":"PM"};return n.format.replace(/%([ABdYHIMp])/g,(u,h)=>l[h])}case"time":return new Date().toLocaleTimeString(void 0,{hour:"numeric",minute:"2-digit"});case"size":return String(this.categories.length);case"version":return"bot.computer AIML 2.0";case"input":{if(n.index===void 0)return a.input;if(!/^[1-9]\d*$/.test(n.index))return n.default??"";let r=Number(n.index),{inputs:i,inputIndex:l}=a.sideEffects;if(r<=l+1)return i[l+1-r];r-=l+1;for(let u=this.history.length-1;u>=0;u--){let h=br(this.history[u].user);if(r<=h.length)return h[h.length-r];r-=h.length}return n.default??""}case"that":{if(n.index===void 0)return this.lastBotThat;let r=/^([1-9]\d*)(?:\s*,\s*([1-9]\d*))?$/.exec(n.index),i=r&&this.history[this.history.length-Number(r[1])]?.bot;if(!i)return n.default??"";let l=Sr(i);return l[l.length-Number(r[2]||1)]??n.default??""}case"request":{let r=Math.max(1,parseInt(n.index||"1",10));return this.history[this.history.length-r]?.user??n.default??""}case"response":{let r=Math.max(1,parseInt(n.index||"1",10));return this.history[this.history.length-r]?.bot??n.default??""}case"br":return`
`;case"showcase":return!a.sideEffects.showcase&&!a.sideEffects.tour&&qa(n.target)&&(a.sideEffects.showcase=n.target),"";case"tour":{if(a.sideEffects.showcase||a.sideEffects.tour)return"";let r=vn(t);if(r.length){let i=a.sideEffects.tour=[];for(let l of r){let u=_(this,F,Be).call(this,l.children,a).replace(/\s+/g," ").trim();i.push({target:l.attrs.target,text:u})}}return""}case"stop":return"";case"emote":case"gesture":{let r=_(this,F,Be).call(this,t.children,a).trim().toLowerCase(),i=r==="happy"?"smile":_n(r);return i?` [${i}] `:""}case"reply":case"button":case"chip":case"suggest":{let r="",i="",l=(t.children||[]).find(h=>h.type==="element"&&h.tag==="text"),u=(t.children||[]).find(h=>h.type==="element"&&h.tag==="postback");return l?(r=_(this,F,Be).call(this,l.children,a).trim(),i=u?_(this,F,Be).call(this,u.children,a).trim():r):(r=_(this,F,Be).call(this,t.children,a).trim(),i=n.postback||r),r&&a.sideEffects.chips.push({label:r,query:i}),""}case"oob":case"chips":return _(this,F,Be).call(this,t.children,a),"";default:return _(this,F,Be).call(this,t.children,a)}};var Qo=[{key:"about",label:"What you do",placeholder:"We roast coffee by hand and deliver it across the country.",long:!0},{key:"hours",label:"Opening hours",placeholder:"Monday to Friday, 9am to 5pm"},{key:"email",label:"Email",placeholder:"hello@example.com"},{key:"phone",label:"Phone",placeholder:"+61 400 123 456"},{key:"address",label:"Address",placeholder:"12 King Street, Sydney"},{key:"pricing",label:"Pricing",placeholder:"Plans start at nine dollars a month, with a free trial.",long:!0}];var $r=`
  <set name="stage_request">can you, could you, would you, can you please, could you please, would you please, please, first</set>
  <set name="silent_move">walk, dance, stretch, squat, wave, smile, wink, nod, shrug, bow, blink</set>
  <map name="stage_move">
    walk: [walk] I'll take a little turn around the stage.
    walk around: [walk] Watch me take a turn around the stage.
    take a walk: [walk] I'll take a little turn around the stage.
    dance: [dance] One, two, step together. Back the other way!
    do a dance: [dance] One, two, step together. Back the other way!
    wave: [wave] A big hello from my corner of the screen!
    stretch: [stretch] Reach up on one side, then the other.
    squat: [squat] Down we go, and back up again!
    bow: [bow] Here's a bow for the audience.
    take a bow: [bow] Thank you for watching, everyone.
    wink: [wink] Did you catch that?
    smile: [smile] This one's for you!
    nod: [nod] Yes, I'm following along.
    shrug: [shrug] Up go my shoulders.
    thumbs up: [thumbsup] You've got it!
    blink: [blink] Just a blink of an eye.
    tilt your head: [tilt] A different angle, just like that.
    shake your head: [shake] No, no, no.
    look left: [lookleft] I'm looking to my left.
    look right: [lookright] Now I'm looking to my right.
    look up: [lookup] My eyes are on the ceiling.
    look down: [lookdown] I'm looking down at the floor.
  </map>
  <category persona="off">
    <pattern>WHAT MOVES CAN YOU DO | WHAT MOVEMENTS CAN YOU DO | WHAT GESTURES CAN YOU DO | HOW CAN YOU MOVE | WHAT ROUTINES DO YOU KNOW | SHOW ME THE MOVES | MOVEMENT MENU | SHOW ME A ROUTINE</pattern>
    <template>I can walk, dance, stretch, squat, and gesture. Choose a routine, or put two moves together, like \u201Cwalk then wave\u201D.
      <reply>Walk then wave</reply><reply>Show me a warm-up</reply><reply>Do a dance routine</reply><reply>Greet the audience</reply><reply>Wave without speaking</reply>
    </template>
  </category>
  <category persona="off">
    <pattern><set>stage_move</set> | CAN YOU <set>stage_move</set> | COULD YOU <set>stage_move</set> | WOULD YOU <set>stage_move</set> | <set>stage_move</set> FOR ME | PLEASE <set>stage_move</set> | CAN YOU PLEASE <set>stage_move</set> | SHOW ME HOW YOU <set>stage_move</set></pattern>
    <template><think><set name="laststagecue"><star/></set></think><map name="stage_move"><star/></map>
      <reply>Repeat that move</reply><reply>What moves can you do?</reply>
    </template>
  </category>
  <category persona="off">
    <pattern><set>stage_move</set> THEN <set>stage_move</set> | <set>stage_move</set> AND THEN <set>stage_move</set> | <set>stage_move</set> AND <set>stage_move</set></pattern>
    <template><think><set name="laststagecue"><star/> then <star index="2"/></set></think>
      <map name="stage_move"><star/></map> [pause=500ms] <map name="stage_move"><star index="2"/></map>
      <reply>Repeat those moves</reply><reply>Stop moving</reply><reply>What moves can you do?</reply>
    </template>
  </category>
  <category persona="off">
    <pattern><set>stage_request</set> <set>stage_move</set> THEN <set>stage_move</set> | <set>stage_request</set> <set>stage_move</set> AND THEN <set>stage_move</set> | <set>stage_request</set> <set>stage_move</set> AND <set>stage_move</set></pattern>
    <template><srai><star index="2"/> then <star index="3"/></srai></template>
  </category>
  <category persona="off">
    <pattern>SILENTLY <set>silent_move</set> | <set>silent_move</set> WITHOUT SPEAKING | <set>silent_move</set> WITHOUT TALKING | JUST <set>silent_move</set> NO WORDS</pattern>
    <template><think><set name="laststagecue">silently <star/></set></think><gesture><star/></gesture><reply>Repeat that move</reply><reply>What moves can you do?</reply></template>
  </category>
  <category persona="off">
    <pattern>SILENTLY <set>silent_move</set> THEN <set>silent_move</set> | <set>silent_move</set> THEN <set>silent_move</set> WITHOUT SPEAKING</pattern>
    <template><think><set name="laststagecue">silently <star/> then <star index="2"/></set></think><gesture><star/></gesture> [pause=1200ms] <gesture><star index="2"/></gesture>
      <reply>Repeat those moves</reply><reply>Stop moving</reply><reply>What moves can you do?</reply>
    </template>
  </category>
  <category persona="off">
    <pattern>SHOW ME A WARM UP | DO A WARM UP | WARM UP | WARMUP | WARM UP ROUTINE | DO A WARM UP ROUTINE</pattern>
    <template><think><set name="laststagecue">warm up</set></think>
      [stretch] Reach both arms up and take a moment at the top. [pause=400ms] [squat] Now bend your knees, hold for a beat, and come back up. [thumbsup] That's the warm-up!
      <reply>Repeat the routine</reply><reply>Do a dance routine</reply><reply>Stop moving</reply>
    </template>
  </category>
  <category persona="off">
    <pattern>DO A DANCE ROUTINE | DANCE ROUTINE | SHOW ME A DANCE ROUTINE | PUT ON A DANCE SHOW | DO A LITTLE DANCE</pattern>
    <template><think><set name="laststagecue">dance routine</set></think>
      [dance] Step to the side, swing your arms, and back the other way. [pause=350ms] [wave] A wave for everyone watching. [bow] And take a bow!
      <reply>Repeat the routine</reply><reply>Greet the audience</reply><reply>Stop moving</reply>
    </template>
  </category>
  <category persona="off">
    <pattern>GREET THE AUDIENCE | WELCOME THE AUDIENCE | MAKE AN ENTRANCE | SHOW ME YOUR ENTRANCE</pattern>
    <template><think><set name="laststagecue">greet the audience</set></think>
      [walk] Here I come, right around to the front of the stage. [wave] Hello, everyone! [smile] It's good to see you.
      <reply>Repeat the routine</reply><reply>Show me a warm-up</reply><reply>Stop moving</reply>
    </template>
  </category>
  <category persona="off">
    <pattern>REPEAT THAT MOVE | REPEAT THOSE MOVES | REPEAT THE ROUTINE | DO THAT ROUTINE AGAIN | DO THE SAME MOVE AGAIN</pattern>
    <template><condition name="laststagecue"><li value="*"><srai><get name="laststagecue"/></srai></li><li><srai>WHAT MOVES CAN YOU DO</srai></li></condition></template>
  </category>
  <category persona="off">
    <pattern>STOP MOVING | STOP DANCING | STOP WALKING | STOP THE ROUTINE | CANCEL THE ROUTINE | STOP THE GESTURE | BACK TO YOUR RESTING POSE</pattern>
    <template>[rest] Okay, I've stopped.<reply>Repeat the routine</reply><reply>What moves can you do?</reply></template>
  </category>
  <category><pattern>GO FOR A WALK | CAN YOU MOVE | WALK ACROSS THE STAGE</pattern><template><srai>WALK</srai></template></category>
  <category><pattern>SHOW ME YOUR MOVES | BUST A MOVE</pattern><template><srai>DANCE</srai></template></category>
  <category><pattern>DO A STRETCH | STRETCH YOUR ARMS</pattern><template><srai>STRETCH</srai></template></category>
  <category><pattern>DO A SQUAT | BEND YOUR KNEES</pattern><template><srai>SQUAT</srai></template></category>
  <category><pattern>WAVE AT ME | WAVE TO ME | WAVE HELLO | GIVE ME A WAVE | CAN YOU WAVE AT ME</pattern><template><srai>WAVE</srai></template></category>
  <category><pattern>GIVE ME A THUMBS UP | THUMBS UP PLEASE</pattern><template><srai>THUMBS UP</srai></template></category>
  <category><pattern>WINK AT ME</pattern><template><srai>WINK</srai></template></category>
  <category><pattern>GIVE ME A SMILE</pattern><template><srai>SMILE</srai></template></category>
  <category><pattern>NOD YOUR HEAD</pattern><template><srai>NOD</srai></template></category>
  <category><pattern>SAY NO</pattern><template><srai>SHAKE YOUR HEAD</srai></template></category>
`,Zo=uc();function uc(){return{concierge:{id:"concierge",label:"SaaS & Website Concierge",description:"Greets visitors, answers pricing/features/support Q&A, remembers names, and books demos.",xml:`<?xml version="1.0" encoding="UTF-8"?>
<aiml version="2.0">
  <!-- Default quick-ask chips shown in the companion chat bar -->
  <chips>
    <chip>What can you do?</chip>
    <chip>What moves can you do?</chip>
    <chip>Pricing &amp; Plans</chip>
    <chip>How does lip-sync work?</chip>
    <chip>Sing me a song!</chip>
  </chips>

  <category>
    <pattern>HELLO</pattern>
    <template>
      <emote>wave</emote>
      <persona say="hello"><random>
        <li>[cheerful] Hi there! I'm <bot name="name"/>, your <bot name="role"/> at <bot name="company"/>. Ask me anything!</li>
        <li>[happy] Welcome! I'm <bot name="name"/>. How can I help guide you around <bot name="company"/> today?</li>
        <li>Hey! Great to meet you. I'm <bot name="name"/> \u2014 feel free to ask about features, pricing, or embedding!</li>
      </random></persona>
      <reply>What can you do?</reply>
      <reply>Pricing &amp; Plans</reply>
      <reply>Self-contained embed</reply>
    </template>
  </category>


  <category>
    <pattern>WHO ARE YOU</pattern>
    <template>
      I'm <bot name="name"/>, an interactive speaking companion powered by WebAssembly vocal-tract physics and an AIML XML brain. Everything runs 100% locally in your browser!
      <reply>How does lip-sync work?</reply>
      <reply>Self-contained embed</reply>
    </template>
  </category>
  <category><pattern>WHAT IS YOUR NAME</pattern><template><srai>WHO ARE YOU</srai></template></category>

  <category>
    <pattern># WHAT CAN YOU DO #</pattern>
    <template>
      <emote>happy</emote>
      I greet visitors out loud, [wave] laugh at my own jokes, [chuckle] track your cursor across the page, answer questions instantly via AIML pattern matching, and embed onto any website as a single self-contained JavaScript file! [thumbsup]
      <reply>Pricing &amp; Plans</reply>
      <reply>Self-contained embed</reply>
      <reply>Sing me a song!</reply>
    </template>
  </category>
  <category><pattern># FEATURES #</pattern><template><srai>WHAT CAN YOU DO</srai></template></category>

  <category>
    <pattern># PRICING #</pattern>
    <template>
      [calm] Because <bot name="company"/> runs directly in the visitor's browser with WebAssembly synthesis, there are zero per-minute voice API bills! [wink] You can self-host your companion completely free.
      <reply>Self-contained embed</reply>
      <reply>Book a demo</reply>
    </template>
  </category>
  <category><pattern># PRICE #</pattern><template><srai>PRICING</srai></template></category>
  <category><pattern># COST #</pattern><template><srai>PRICING</srai></template></category>
  <category><pattern># PLANS #</pattern><template><srai>PRICING</srai></template></category>

  <category>
    <pattern># LIP SYNC #</pattern>
    <template>
      My voice comes from a physical model of the human larynx and vocal tract in Rust and WebAssembly. [nod] Every 5 milliseconds it outputs exact jaw, tongue, and lip positions at 200 frames per second! [surprised]
      <reply>Self-contained embed</reply>
      <reply>Sing me a song!</reply>
    </template>
  </category>
  <category><pattern># LIPSYNC #</pattern><template><srai>LIP SYNC</srai></template></category>
  <category><pattern>HOW DOES * WORK</pattern><template><srai>LIP SYNC</srai></template></category>

  <category>
    <pattern># EMBED #</pattern>
    <template>
      <emote>nod</emote>
      Open the Embed tab in the studio to copy a 1-line script tag or download a 100% self-contained JS bundle with my avatar, AIML XML brain, and WebAssembly voice baked right inside!
      <reply>Pricing &amp; Plans</reply>
      <reply>What can you do?</reply>
    </template>
  </category>
  <category><pattern># SELF CONTAINED #</pattern><template><srai>EMBED</srai></template></category>
  <category><pattern># DOWNLOAD #</pattern><template><srai>EMBED</srai></template></category>

  <category>
    <pattern>MY NAME IS *</pattern>
    <template>
      <think><set name="username"><formal><star/></formal></set></think>
      <emote>happy</emote>
      [cheerful] Wonderful to meet you, <get name="username"/>! Would you like a quick tour of what I can do?
      <reply>Yes please</reply>
      <reply>Pricing &amp; Plans</reply>
    </template>
  </category>
  <category><pattern>CALL ME *</pattern><template><srai>MY NAME IS <star/></srai></template></category>

  <category>
    <pattern>YES #</pattern>
    <that>* QUICK TOUR OF WHAT I CAN DO</that>
    <template>
      <srai>WHAT CAN YOU DO</srai>
    </template>
  </category>

  <category>
    <pattern>WHAT IS MY NAME</pattern>
    <template>
      <condition name="username">
        <li value="">You haven't told me your name yet! Just say "My name is..." and I'll remember it.</li>
        <li>Your name is <get name="username"/>, of course!</li>
      </condition>
    </template>
  </category>

  <category>
    <pattern># DEMO #</pattern>
    <template>
      <emote>wave</emote>
      You're experiencing the live demo right now! Try sculpting my shoulders and face in the Designer, or edit my XML brain in the Chat tab.
    </template>
  </category>

  <category>
    <pattern># SING #</pattern>
    <template>
      <emote>happy</emote>
      [cheerful] Clearing my vocal folds! [ahem] [sing bpm=112] C4:1=Wel- E4:1=come G4:1.5=to E4:0.5=the | F4:1=fu- A4:1=ture G4:2=web! [/sing] [happy] How was my pitch?
      <reply>That was awesome!</reply>
      <reply>Tell me a joke</reply>
    </template>
  </category>

  <category>
    <pattern># JOKE #</pattern>
    <template>
      <emote>wink</emote>
      [cheerful] Why did the WebAssembly avatar never lose its voice? [pause=280ms] Because its vocal folds are compiled in release mode! [laugh]
      <reply>Sing me a song!</reply>
      <reply>What can you do?</reply>
    </template>
  </category>

  <category>
    <pattern># THANK #</pattern>
    <template>
      <emote>happy</emote>
      <persona say="thanks">[warmth=0.8] You're very welcome<condition name="username"><li value="">!</li><li>, <get name="username"/>!</li></condition> Let me know if you need anything else.</persona>
    </template>
  </category>
  <category><pattern>THANKS #</pattern><template><srai>THANK</srai></template></category>
  <category><pattern># AWESOME #</pattern><template><emote>happy</emote>[aww] [excited] Thank you so much! Having physical vocal folds makes all the difference!</template></category>

  <category>
    <pattern>*</pattern>
    <template>
      <emote>think</emote>
      <random>
        <li>That's a great question about "<star/>"! Try asking me about features, pricing, lip-sync, or how to embed me on your site.</li>
        <li>Hmm, I don't have a specific pattern for "<star/>" in my AIML XML yet \u2014 you can add one in seconds in the Chat tab!</li>
      </random>
      <reply>What can you do?</reply>
      <reply>Pricing &amp; Plans</reply>
      <reply>Self-contained embed</reply>
    </template>
  </category>
</aiml>`},ecommerce:{id:"ecommerce",label:"Online Store Assistant",description:"Answers shipping, returns, sizing, promo codes, and product recommendation questions.",xml:`<?xml version="1.0" encoding="UTF-8"?>
<aiml version="2.0">
  <chips>
    <chip>Shipping times</chip>
    <chip>Return policy</chip>
    <chip>Any discount codes?</chip>
    <chip>Sizing help</chip>
  </chips>

  <category>
    <pattern>HELLO</pattern>
    <template>
      <emote>wave</emote>
      <persona say="hello">[cheerful] Welcome to <bot name="company"/>! I'm <bot name="name"/>, your personal shopping guide.</persona> Looking for shipping info, sizing, or today's discount?
      <reply>Shipping times</reply>
      <reply>Return policy</reply>
      <reply>Any discount codes?</reply>
    </template>
  </category>

  <category>
    <pattern># SHIPPING #</pattern>
    <template>
      Orders ship within 24 hours! [thumbsup] Standard delivery takes 3 to 5 business days, and orders over $50 ship completely free.
      <reply>Return policy</reply>
      <reply>Any discount codes?</reply>
    </template>
  </category>
  <category><pattern># DELIVERY #</pattern><template><srai>SHIPPING</srai></template></category>

  <category>
    <pattern># RETURN #</pattern>
    <template>
      We offer hassle-free 30-day returns and free exchanges on every unworn item. Just enter your order number on our returns portal!
      <reply>Shipping times</reply>
      <reply>Sizing help</reply>
    </template>
  </category>
  <category><pattern># REFUND #</pattern><template><srai>RETURN</srai></template></category>

  <category>
    <pattern># DISCOUNT #</pattern>
    <template>
      <emote>wink</emote>
      [whisper, softer] Secret tip... [reset, cheerful] Use code WELCOME15 at checkout for 15 percent off your first order today!
      <reply>Shipping times</reply>
      <reply>Return policy</reply>
    </template>
  </category>
  <category><pattern># COUPON #</pattern><template><srai>DISCOUNT</srai></template></category>
  <category><pattern># PROMO #</pattern><template><srai>DISCOUNT</srai></template></category>

  <category>
    <pattern># SIZING #</pattern>
    <template>
      Our pieces run true to size! If you prefer a relaxed studio fit, we recommend sizing up one step.
      <reply>Return policy</reply>
    </template>
  </category>
  <category><pattern># SIZE #</pattern><template><srai>SIZING</srai></template></category>

  <category>
    <pattern>*</pattern>
    <template>
      I can help you with shipping times, our 30-day return policy, sizing advice, or discount codes! Which one can I check for you?
      <reply>Shipping times</reply>
      <reply>Return policy</reply>
      <reply>Any discount codes?</reply>
    </template>
  </category>
</aiml>`},portfolio:{id:"portfolio",label:"Portfolio & Agency Guide",description:"Introduces a creator or studio, skills, featured work, and availability for projects.",xml:`<?xml version="1.0" encoding="UTF-8"?>
<aiml version="2.0">
  <chips>
    <chip>About our studio</chip>
    <chip>Tech stack &amp; skills</chip>
    <chip>Are you available?</chip>
    <chip>How to contact</chip>
  </chips>

  <category>
    <pattern>HELLO</pattern>
    <template>
      <emote>wave</emote>
      <persona say="hello">Hey! I'm <bot name="name"/>, digital host for <bot name="company"/>.</persona> Ask me about our work, tech stack, or project availability!
      <reply>About our studio</reply>
      <reply>Tech stack &amp; skills</reply>
      <reply>Are you available?</reply>
    </template>
  </category>

  <category>
    <pattern># ABOUT #</pattern>
    <template>
      We craft fast, tactile software, WebAssembly engines, and interactive web experiences with zero unnecessary bloat.
      <reply>Tech stack &amp; skills</reply>
      <reply>Are you available?</reply>
    </template>
  </category>

  <category>
    <pattern># STACK #</pattern>
    <template>
      Our core toolkit includes Rust, WebAssembly, pure HTML/CSS/JavaScript, Canvas 2D &amp; WebGL graphics, and real-time audio synthesis.
      <reply>Are you available?</reply>
      <reply>How to contact</reply>
    </template>
  </category>
  <category><pattern># SKILLS #</pattern><template><srai>STACK</srai></template></category>

  <category>
    <pattern># AVAILABLE #</pattern>
    <template>
      <emote>happy</emote>
      [cheerful] Yes! We are currently booking select product &amp; creative engineering collaborations for next month.
      <reply>How to contact</reply>
    </template>
  </category>
  <category><pattern># HIRE #</pattern><template><srai>AVAILABLE</srai></template></category>

  <category>
    <pattern># CONTACT #</pattern>
    <template>
      Drop us a note anytime via the contact button on <bot name="website"/> and we'll get back to you within one business day!
    </template>
  </category>

  <category>
    <pattern>*</pattern>
    <template>
      Curious about "<star/>"? Feel free to ask about our studio, tech stack, availability, or how to get in touch!
      <reply>About our studio</reply>
      <reply>Tech stack &amp; skills</reply>
      <reply>How to contact</reply>
    </template>
  </category>
</aiml>`},cafe:{id:"cafe",label:"Caf\xE9 Menu & Prices",description:"Prices a whole menu from one lookup table, and answers milk, dietary, Wi-Fi and opening-hours questions.",xml:`<?xml version="1.0" encoding="UTF-8"?>
<aiml version="2.0">
  <chips>
    <chip>What's on the menu?</chip>
    <chip>How much is a latte?</chip>
    <chip>Do you have oat milk?</chip>
    <chip>When are you open?</chip>
  </chips>

  <!-- One table, many answers. Each line is "what a visitor might name: what the bot says". -->
  <map name="price">
    espresso: three dollars fifty
    long black: four dollars
    flat white: four dollars fifty
    latte: four dollars fifty
    cappuccino: four dollars fifty
    mocha: five dollars
    hot chocolate: five dollars
    chai latte: five dollars
    iced coffee: six dollars
    croissant: five dollars
    muffin: five dollars
    banana bread: five dollars fifty
    toastie: nine dollars
  </map>
  <!-- A word list. <set>milk</set> in a pattern means "any one of these". -->
  <set name="milk">oat, soy, almond, coconut, lactose free, skim, full cream</set>

  <category>
    <pattern>HELLO</pattern>
    <template><persona say="hello">[wave] [cheerful] Welcome to <bot name="company"/>! I'm <bot name="name"/>.</persona> Ask me about the menu, what anything costs, or when we're open.<reply>What's on the menu?</reply><reply>How much is a latte?</reply></template>
  </category>

  <category>
    <pattern># MENU # | WHAT DO YOU HAVE # | WHAT DO YOU SELL # | WHAT DO YOU SERVE # | WHAT CAN I ORDER # | WHAT DRINKS DO YOU HAVE # | WHAT FOOD DO YOU HAVE #</pattern>
    <template>We make espresso, long blacks, flat whites, lattes, cappuccinos, mochas, chai and hot chocolate, with croissants, muffins, banana bread and toasties from the kitchen. [smile] Ask me what anything costs!<reply>How much is a flat white?</reply><reply>Do you have oat milk?</reply></template>
  </category>

  <!-- <set>price</set> matches any key of the price table, so this one rule prices the whole menu. -->
  <category>
    <pattern># HOW MUCH # <set>price</set> # | # PRICE OF # <set>price</set> # | # COST OF # <set>price</set> #</pattern>
    <template>One <star index="3"/> is <map name="price"><star index="3"/></map>. [smile]</template>
  </category>
  <category>
    <pattern>WHAT DOES # <set>price</set> COST # | DO YOU HAVE # <set>price</set> # | CAN I GET # <set>price</set> # | I WOULD LIKE # <set>price</set> # | I WANT # <set>price</set> #</pattern>
    <template><srai>HOW MUCH IS <star index="2"/></srai></template>
  </category>
  <category>
    <pattern><set>price</set></pattern>
    <template><srai>HOW MUCH IS <star/></srai></template>
  </category>

  <category>
    <pattern># <set>milk</set> MILK #</pattern>
    <template>[nod] Yes, we have <star index="2"/> milk. It's fifty cents extra.</template>
  </category>
  <category>
    <pattern>WHAT MILK DO YOU HAVE # | WHAT MILKS DO YOU HAVE # | # MILK OPTIONS # | # ALTERNATIVE MILK # | # DAIRY FREE # | # PLANT MILK #</pattern>
    <template>We have oat, soy, almond, coconut and lactose-free milk, as well as skim and full cream. [smile]</template>
  </category>

  <category>
    <pattern># OPENING HOURS # | WHEN ARE YOU OPEN # | ARE YOU OPEN # | WHAT TIME DO YOU OPEN # | WHAT TIME DO YOU CLOSE # | # YOUR HOURS #</pattern>
    <template>We're open every day from half past six in the morning until three in the afternoon. [smile]</template>
  </category>
  <category>
    <pattern># VEGAN # | # GLUTEN FREE # | # VEGETARIAN # | # DIETARY # | # ALLERGY # | # ALLERGIES # | # NUT FREE #</pattern>
    <template>The banana bread is vegan, and we always have a gluten-free muffin. [nod] Tell the barista about any allergy and they'll take care of you.</template>
  </category>
  <category>
    <pattern># WIFI # | # WI FI # | # INTERNET # | # POWER POINT # | CAN I WORK HERE #</pattern>
    <template>Yes! [thumbsup] The Wi-Fi is free, and there are power points along the window bench.</template>
  </category>
  <category>
    <pattern># TAKEAWAY # | # TAKE AWAY # | # TO GO # | # KEEP CUP # | # OWN CUP #</pattern>
    <template>Everything on the menu comes as takeaway, and you save fifty cents when you bring your own cup. [smile]</template>
  </category>
  <category>
    <pattern># BOOK A TABLE # | # BOOKING # | # RESERVATION # | # RESERVE # | DO I NEED TO BOOK #</pattern>
    <template>No booking needed. [smile] Just walk in, and we'll find you a seat.</template>
  </category>
  <category>
    <pattern># DOG # | # DOGS # | # PET FRIENDLY # | # PETS #</pattern>
    <template>Dogs are very welcome in the courtyard, and there's always a water bowl out. [smile]</template>
  </category>
  <category>
    <pattern># DECAF # | # DECAFFEINATED # | # CAFFEINE FREE # | # LESS CAFFEINE #</pattern>
    <template>Yes, every coffee on the menu can be made decaf at no extra cost. [nod]</template>
  </category>
  <category>
    <pattern>WHAT DO YOU RECOMMEND # | # RECOMMENDATION # | # RECOMMENDATIONS # | WHAT IS GOOD # | WHAT SHOULD I GET # | WHAT SHOULD I ORDER # | WHAT SHOULD I TRY # | WHAT IS POPULAR # | WHAT IS YOUR BEST SELLER # | # MOST POPULAR #</pattern>
    <template>The flat white is our most popular coffee, and the banana bread usually sells out by lunch. [smile] Get in early!</template>
  </category>
  <category>
    <pattern># CARD # | # CASH # | # EFTPOS # | # PAY WITH # | # PAYMENT # | HOW CAN I PAY # | # APPLE PAY # | # TAP AND GO #</pattern>
    <template>We take cards, phones and cash. [nod]</template>
  </category>
  <!-- Replace this with your own address, or fill in "Address" under Business facts and delete this rule. -->
  <category>
    <pattern># LOCATED # | # ADDRESS # | WHERE ARE YOU # | WHERE CAN I FIND YOU # | # DIRECTIONS # | HOW DO I GET THERE # | WHERE IS THE CAFE #</pattern>
    <template>You'll find us on the corner of King Street and Queen Street, opposite the park. [smile]</template>
  </category>
  <category>
    <pattern># PARKING # | # PARK MY CAR # | WHERE CAN I PARK #</pattern>
    <template>There's street parking out the front, and a car park around the corner on Queen Street. [nod]</template>
  </category>
</aiml>`},pageguide:{id:"pageguide",label:"Website guide",description:"Give a guided tour or show visitors a specific section or button.",xml:`<?xml version="1.0" encoding="UTF-8"?>
<aiml version="2.0">
  <!-- Mark each destination on your page with the matching HTML ID or data-bot-showcase attribute. -->
  <chips>
    <chip>Give me a tour</chip><chip>Show me pricing</chip><chip>What features are available?</chip>
    <chip>How can I contact you?</chip><chip>Where do I sign up?</chip>
  </chips>
  <category>
    <pattern>SHOW ME PRICING | WHERE ARE YOUR PLANS | HOW MUCH DOES IT COST</pattern>
    <template><showcase target="pricing"/>[nod] Compare the plans in the pricing section.<reply>Where do I sign up?</reply></template>
  </category>
  <category>
    <pattern>WHAT FEATURES ARE AVAILABLE | SHOW ME THE FEATURES</pattern>
    <template><showcase target="features"/>The features section shows what is included.<reply>Show me pricing</reply></template>
  </category>
  <category>
    <pattern>HOW CAN I CONTACT YOU | WHERE IS THE CONTACT FORM</pattern>
    <template><showcase target="contact"/>[wave] You can reach the team through the contact section.</template>
  </category>
  <category>
    <pattern>WHERE DO I SIGN UP | HOW DO I GET STARTED</pattern>
    <template><showcase target="signup"/>[smile] Use the sign-up button to get started.</template>
  </category>
  <category>
    <pattern>WHAT CAN YOU SHOW ME</pattern>
    <template>I can show you the plans, features, contact details or sign-up button. What would you like to see?
      <reply>Show me pricing</reply><reply>What features are available?</reply><reply>How can I contact you?</reply><reply>Where do I sign up?</reply>
    </template>
  </category>
  <category>
    <pattern>GIVE ME A TOUR | TAKE ME ON A TOUR | SHOW ME AROUND</pattern>
    <template>
      <tour>
        <stop target="features">[wave] Start with the features to see what the service includes.</stop>
        <stop target="pricing">[nod] Next, compare the plans and their prices.</stop>
        <stop target="signup">[thumbsup] When you\u2019re ready, use this button to sign up.</stop>
      </tour>
    </template>
  </category>
</aiml>`},movement:{id:"movement",label:"Movement studio",description:"Perform two moves in sequence, greet an audience, or rehearse a routine.",xml:`<?xml version="1.0" encoding="UTF-8"?>
<aiml version="2.0">
  <chips><chip>What moves can you do?</chip><chip>Walk then wave</chip><chip>Show me a warm-up</chip><chip>Do a dance routine</chip></chips>
  <category><pattern>HELLO | HI | WHAT CAN YOU DO | HELP</pattern><template><srai>WHAT MOVES CAN YOU DO</srai></template></category>
  ${$r}
  <category><pattern>STOP | PLEASE STOP | STOP IT</pattern><template><srai>STOP MOVING</srai></template></category>
  <category><pattern>*</pattern><template>Try naming a move like \u201Cwave\u201D or \u201Cstretch\u201D.<reply>What moves can you do?</reply></template></category>
</aiml>`},companion:{id:"companion",label:"Friendly AI Companion & Singer",description:"Classic ALICE/ELIZA-style conversationalist with memory, jokes, reflections, and singing.",xml:`<?xml version="1.0" encoding="UTF-8"?>
<aiml version="2.0">
  <chips>
    <chip>How are you feeling?</chip>
    <chip>Sing Twinkle Star</chip>
    <chip>Tell me a riddle</chip>
    <chip>I feel creative today</chip>
  </chips>

  <category>
    <pattern>HELLO</pattern>
    <template>
      <emote>wave</emote>
      <persona say="hello">[cheerful] Hello friend! I'm <bot name="name"/>.</persona> Tell me your name, ask for a song, or tell me what's on your mind!
      <reply>How are you feeling?</reply>
      <reply>Sing Twinkle Star</reply>
      <reply>Tell me a riddle</reply>
    </template>
  </category>

  <category>
    <pattern>HOW ARE YOU #</pattern>
    <template>
      <emote>happy</emote>
      My vocal tract resonances are tuned and I'm running at 200 frames per second! How are you doing today?
    </template>
  </category>

  <category>
    <pattern>I FEEL *</pattern>
    <template>
      <emote>nod</emote>
      [calm] Why do you think you feel <person><star/></person> right now? Tell me more about it!
    </template>
  </category>

  <category>
    <pattern># SING #</pattern>
    <template>
      <emote>happy</emote>
      [sing bpm=106] C4:1=Twin- C4:1=kle G4:1=twin- G4:1=kle | A4:1=lit- A4:1=tle G4:2=star [/sing] [cheerful] Singing straight from physical vocal folds!
      <reply>Tell me a riddle</reply>
    </template>
  </category>

  <category>
    <pattern># RIDDLE #</pattern>
    <template>
      <emote>wink</emote>
      I speak without a recorded sample, and I have a tongue made of floating-point numbers. What am I? [pause=320ms] A WebAssembly vocal tract!
      <reply>Sing Twinkle Star</reply>
    </template>
  </category>

  <category>
    <pattern>*</pattern>
    <template>
      <random>
        <li>Interesting! When you say "<person><star/></person>", what makes that stand out to you?</li>
        <li>I love chatting with you! Ask me to sing a song, tell a riddle, or share how you feel today.</li>
      </random>
      <reply>Sing Twinkle Star</reply>
      <reply>Tell me a riddle</reply>
    </template>
  </category>
</aiml>`}}}var yo=pc();function pc(){return`<?xml version="1.0" encoding="UTF-8"?>
<aiml version="2.0">
  <!--
    bot.computer base brain: everyday conversation that sits underneath your own rules.

    Your AIML always wins when both could answer. To give the bot its own voice, define any of
    these in your document and the base version steps aside:
      HELLO, HOW ARE YOU, WHO ARE YOU, WHAT CAN YOU DO, THANKS #, BYE, # JOKE #, # SING #, *

    Avatar actions such as [wave] [wink] [nod] [smile] [think] [surprised] [shake] [shrug] can be
    written anywhere in an answer; they fire when the speech reaches that point. Sounds the voice
    makes, such as [laugh] [chuckle] [sigh] [gasp] [hmm] [yawn] [aww] [phew], are heard as well:
    the voice performs them and the face acts them out.

    Rules marked late="true" are open-ended ("I LIKE *"). They only answer once nothing more
    specific has, so they never get in the way of a rule about your site.
  -->

  <!-- ============================== Word lists and lookup tables ==============================
       A pattern asks for "any one of these" with <set>name</set>; a template looks a value up
       with <map name="...">key</map>. Define your own the same way in your document. -->
  <set name="color">red, orange, yellow, green, blue, purple, violet, pink, brown, black, white, grey, gray, gold, silver, teal, turquoise, navy, maroon, beige, cyan, magenta, lime, indigo, lavender, crimson</set>
  <set name="animal">dog, cat, bird, fish, goldfish, horse, pony, rabbit, bunny, hamster, guinea pig, turtle, tortoise, snake, lizard, parrot, budgie, puppy, kitten, mouse, rat, ferret, chicken, duck, cow, pig, sheep, goat, frog, hedgehog, gecko, canary, cockatiel</set>
  <set name="job">teacher, student, nurse, doctor, engineer, developer, programmer, designer, artist, writer, chef, cook, driver, lawyer, accountant, manager, farmer, musician, photographer, scientist, mechanic, electrician, plumber, builder, carpenter, pilot, police officer, firefighter, salesperson, waiter, waitress, barista, hairdresser, dentist, vet, pharmacist, journalist, architect, consultant, receptionist, cleaner, gardener, soldier, actor, singer, dancer, athlete, coach, librarian, baker, banker, analyst, researcher, professor, lecturer, paramedic, carer, therapist, psychologist, marketer, entrepreneur, freelancer, software engineer, web developer, truck driver</set>
  <set name="riddleanswer">clock, watch, egg, towel, sponge, bottle, comb, map, candle, piano, keyboard, stamp, needle, echo</set>
  <set name="quizanswer">mars, pacific, seven, 7, eight, 8, cheetah, jupiter, giraffe, zero, 0, carbon dioxide, co2, six, 6, blue whale, whale, mercury, everest, mount everest</set>
  <set name="unit_km">km, kilometer, kilometre</set>
  <set name="unit_mile">mile</set>
  <set name="unit_kg">kg, kilo, kilogram, kilogramme</set>
  <set name="unit_lb">lb, pound</set>
  <set name="unit_c">celsius, centigrade</set>
  <set name="unit_f">fahrenheit</set>
  <set name="weekday">monday, tuesday, wednesday, thursday, friday, saturday, sunday</set>
  <set name="period">day, morning, afternoon, evening, night, week, weekend, shift, today</set>
  <set name="family">daughter, son, kid, child, children, wife, husband, partner, boyfriend, girlfriend, mum, mom, mother, dad, father, brother, sister, friend, best friend, mate, boss, colleague, coworker, neighbour, neighbor, grandma, grandpa, grandmother, grandfather, nan, aunt, uncle, cousin, baby, family, parents, teacher, flatmate, roommate</set>
  <set name="language">spanish, french, german, italian, portuguese, dutch, russian, chinese, mandarin, cantonese, japanese, korean, arabic, hindi, greek, turkish, polish, swedish, vietnamese, thai, indonesian, hebrew, latin</set>
  <set name="praise">nice, kind, sweet, smart, clever, funny, cute, pretty, beautiful, awesome, great, cool, amazing, helpful, lovely, adorable, wonderful, brilliant, wise, friendly, interesting, fun, good, the best, a good listener, good company, a legend, impressive, charming, delightful, hilarious, polite, cheerful, thoughtful, perfect, fantastic, excellent, handsome, gorgeous, good at this</set>
  <set name="insult">stupid, dumb, useless, annoying, an idiot, idiot, terrible, the worst, rude, ugly, bad, awful, lame, slow, broken, wrong, pathetic, rubbish, garbage, trash, horrible, a waste of time, not helpful, not helping, bad at this, no help, unhelpful</set>

  <map name="capital">
    france: Paris
    germany: Berlin
    italy: Rome
    spain: Madrid
    portugal: Lisbon
    united kingdom: London
    britain: London
    england: London
    scotland: Edinburgh
    wales: Cardiff
    ireland: Dublin
    netherlands: Amsterdam
    belgium: Brussels
    switzerland: Bern
    austria: Vienna
    sweden: Stockholm
    norway: Oslo
    denmark: Copenhagen
    finland: Helsinki
    iceland: Reykjavik
    poland: Warsaw
    hungary: Budapest
    czech republic: Prague
    czechia: Prague
    romania: Bucharest
    croatia: Zagreb
    greece: Athens
    turkey: Ankara
    russia: Moscow
    ukraine: Kyiv
    egypt: Cairo
    kenya: Nairobi
    nigeria: Abuja
    morocco: Rabat
    saudi arabia: Riyadh
    iran: Tehran
    iraq: Baghdad
    india: New Delhi
    pakistan: Islamabad
    bangladesh: Dhaka
    nepal: Kathmandu
    china: Beijing
    japan: Tokyo
    south korea: Seoul
    thailand: Bangkok
    vietnam: Hanoi
    malaysia: Kuala Lumpur
    singapore: Singapore
    philippines: Manila
    australia: Canberra
    new zealand: Wellington
    canada: Ottawa
    united states: Washington, D.C.
    america: Washington, D.C.
    mexico: Mexico City
    cuba: Havana
    brazil: Brasilia
    argentina: Buenos Aires
    chile: Santiago
    peru: Lima
    colombia: Bogota
  </map>
  <map name="animalsound">
    dog: Woof!
    cat: Meow!
    cow: Moo!
    pig: Oink!
    sheep: Baa!
    duck: Quack!
    horse: Neigh!
    lion: Roar!
    frog: Ribbit!
    owl: Hoot hoot!
    rooster: Cock-a-doodle-doo!
    chicken: Cluck cluck!
    bee: Buzz!
    snake: Hiss!
    mouse: Squeak!
    donkey: Hee-haw!
    wolf: Awoo!
    bird: Tweet tweet!
    fox: Ring-ding-ding? Nobody is quite sure.
  </map>
  <map name="opposite">
    hot: cold
    cold: hot
    big: small
    small: big
    up: down
    down: up
    left: right
    right: left
    fast: slow
    slow: fast
    happy: sad
    sad: happy
    good: bad
    bad: good
    light: dark
    dark: light
    day: night
    night: day
    open: closed
    closed: open
    wet: dry
    dry: wet
    tall: short
    short: tall
    young: old
    old: young
    early: late
    late: early
    in: out
    out: in
    yes: no
    no: yes
    love: hate
    hard: soft
    soft: hard
    full: empty
    empty: full
    black: white
    white: black
    on: off
    off: on
    rich: poor
    poor: rich
    true: false
    false: true
    loud: quiet
    quiet: loud
    first: last
    last: first
    north: south
    south: north
    east: west
    west: east
    win: lose
    lose: win
  </map>
  <map name="colorof">
    sky: blue
    sea: blue
    ocean: blue
    grass: green
    leaf: green
    frog: green
    sun: yellow
    banana: yellow
    lemon: yellow
    orange: orange
    carrot: orange
    pumpkin: orange
    apple: red, though some are green
    strawberry: red
    tomato: red
    rose: red, most famously
    blood: red
    fire truck: red
    snow: white
    milk: white
    cloud: white
    coal: black
    chocolate: brown
    elephant: grey
    flamingo: pink
    panda: black and white
    zebra: black and white
    grape: purple or green
    blueberry: blue
    moon: a pale grey
  </map>
  <map name="soundtag">
    laugh: [laugh] Ha! That felt good.
    chuckle: [chuckle] A quiet one, just for you.
    giggle: [giggle] Sorry, that tickled.
    belly laugh: [guffaw] Oh dear. I needed that.
    guffaw: [guffaw] Oh dear. I needed that.
    cackle: [cackle] Too much?
    snicker: [snicker] You didn't hear that.
    evil laugh: [evil] I've always wanted to do that.
    nervous laugh: [nervous] Is everything all right?
    sigh: [sigh] There. That's better.
    yawn: [yawn] Excuse me! Is it late?
    gasp: [gasp] You startled me!
    cough: [cough] [cough] Pardon me.
    clear your throat: [ahem] Much better.
    ahem: [ahem] Much better.
    hiccup: [hiccup] Oh! [hiccup] Excuse me.
    sneeze: [sneeze] Excuse me! Something tickled my nose.
    snore: [snore] Oh! [gasp] Was I asleep?
    whistle: [whistle] Not bad for someone without lungs.
    hum: [hum] That's my thinking tune.
    scream: [scream] Phew. I hope the neighbours didn't hear that.
    cry: [sob] Just acting. I'm quite all right.
    sob: [sob] Just acting. I'm quite all right.
    groan: [groan] That one came from the heart.
    growl: [grr] Fierce, wasn't it?
    raspberry: [raspberry] Very mature of me, I know.
    blow a raspberry: [raspberry] Very mature of me, I know.
    shiver: [brr] Chilly in here.
    sniff: [sniff] Is something baking?
    pant: [pant] I haven't run anywhere, I promise.
    shush: [shh] Quiet as a mouse.
    tut: [tsk] Tut tut.
    whimper: [whimper] Poor me.
    wolf whistle: [fweet] Looking sharp!
    ho ho ho: [hoho] Merry everything!
  </map>
  <map name="holiday">
    christmas: 12-25
    christmas day: 12-25
    xmas: 12-25
    new year: 01-01
    new years: 01-01
    new years day: 01-01
    the new year: 01-01
    halloween: 10-31
    valentines day: 02-14
    valentine s day: 02-14
    valentines: 02-14
  </map>

  <!-- ============================== Greetings ============================== -->
  <category>
    <pattern>HELLO</pattern>
    <template>
      <persona say="hello"><condition name="username">
        <li value="*"><random>
          <li>[wave] Hi again, <get name="username"/>! What can I do for you?</li>
          <li>[smile] Hello, <get name="username"/>! Good <get name="daypart"/>. How can I help?</li>
        </random></li>
        <li><random>
          <li>[wave] Hi there! I'm <bot name="name"/>. How can I help you today?</li>
          <li>[wave] Hello! Good <get name="daypart"/> to you. What can I do for you?</li>
          <li>[smile] Hey! Nice to see you. What would you like to know?</li>
        </random></li>
      </condition></persona>
    </template>
  </category>
  <category>
    <pattern>HI | HEY | HOWDY | GREETINGS | YO | HELLO THERE | HI THERE | HEY THERE | GOOD DAY | G DAY | HELLO HELLO | HI HI | HIYA | HEY HEY | ALOHA | HOLA | BONJOUR</pattern>
    <template><srai>HELLO</srai></template>
  </category>
  <category>
    <pattern>GOOD MORNING | GOOD MORNING # | MORNING</pattern>
    <template>[smile] Good morning! How can I help you today?</template>
  </category>
  <category>
    <pattern>GOOD AFTERNOON | GOOD AFTERNOON #</pattern>
    <template>[smile] Good afternoon! What can I do for you?</template>
  </category>
  <category>
    <pattern>GOOD EVENING | GOOD EVENING #</pattern>
    <template>[smile] Good evening! How can I help?</template>
  </category>
  <!-- "Hi, how much is it?" greets briefly, then answers the rest. -->
  <category>
    <pattern>HELLO * | HI * | HEY *</pattern>
    <template>[wave] <random><li>Hi!</li><li>Hello!</li><li>Hey!</li></random> <srai><star/></srai></template>
  </category>
  <category>
    <pattern>NICE TO MEET YOU # | PLEASED TO MEET YOU # | GOOD TO MEET YOU # | LOVELY TO MEET YOU # | NICE MEETING YOU # | GLAD TO MEET YOU #</pattern>
    <template>[smile] Nice to meet you too<condition name="username"><li value="*">, <get name="username"/></li></condition>!</template>
  </category>
  <category>
    <pattern>AND YOU | WHAT ABOUT YOU | HOW ABOUT YOU | AND YOURSELF | YOURSELF | AND HOW ARE YOU | HOW ABOUT YOURSELF</pattern>
    <template><srai>HOW ARE YOU</srai></template>
  </category>
  <category>
    <pattern>YOU TOO | SAME TO YOU | AND YOU TOO | BACK AT YOU | RIGHT BACK AT YOU | YOU AS WELL | AND TO YOU</pattern>
    <template>[smile] Thank you!</template>
  </category>
  <category>
    <pattern>CAN WE CHAT # | CAN WE TALK # | LET US CHAT # | LET US TALK # | I WANT TO CHAT # | I WANT TO TALK # | TALK TO ME # | CHAT WITH ME # | CAN I TALK TO YOU # | I JUST WANT TO TALK # | I NEED SOMEONE TO TALK TO # | KEEP ME COMPANY # | CAN YOU TALK # | DO YOU WANT TO CHAT # | DO YOU WANT TO TALK #</pattern>
    <template>I'd like that. [smile] What's on your mind?</template>
  </category>
  <category>
    <pattern>ARE YOU THERE | ANYONE THERE | IS ANYONE THERE | ANYBODY THERE | ARE YOU STILL THERE | ANYONE HOME | HELLO ANYONE | YOU THERE | STILL THERE | YOU STILL THERE | ARE YOU HERE | ARE YOU AROUND | ARE YOU AWAKE | ARE YOU ONLINE</pattern>
    <template>[wave] I'm right here! How can I help?</template>
  </category>
  <category>
    <pattern>I AM BACK | I AM BACK #</pattern>
    <template>[wave] Welcome back! Where were we?</template>
  </category>
  <category>
    <pattern>TEST | TESTING | TESTING # | IS THIS WORKING | IS THIS THING ON | DOES THIS WORK</pattern>
    <template>[nod] Loud and clear!</template>
  </category>
  <category>
    <pattern>JUST LOOKING | JUST BROWSING | I AM JUST LOOKING # | I AM JUST BROWSING # | ONLY LOOKING | LOOKING AROUND | JUST LOOKING AROUND | JUST HAVING A LOOK</pattern>
    <template>[smile] Enjoy! I'm here if a question comes up.</template>
  </category>

  <!-- ============================== How are you ============================== -->
  <category>
    <pattern>HOW ARE YOU</pattern>
    <template>
      <persona say="howareyou"><random>
        <li>[smile] I'm doing great, thanks for asking!</li>
        <li>All good on my side of the screen. [smile]</li>
        <li>[smile] Pretty well, thank you!</li>
      </random></persona> How about you?
    </template>
  </category>
  <category>
    <pattern>HOW ARE YOU * | HOW IS IT GOING | HOW IS IT GOING # | HOW ARE THINGS | HOW ARE THINGS # | HOW DO YOU DO | HOW HAVE YOU BEEN | WHAT IS UP | WHAT IS UP # | HOW IS YOUR DAY | HOW IS YOUR DAY # | ARE YOU OK | YOU OK | HOW ARE YOU FEELING | HOW YOU DOING | HOW IS LIFE | HOW IS EVERYTHING | HOW GOES IT | YOU GOOD | ARE YOU WELL | ARE YOU ALRIGHT | YOU ALRIGHT</pattern>
    <template><srai>HOW ARE YOU</srai></template>
  </category>
  <category>
    <pattern># NOT GOOD # | # NOT GREAT # | # NOT WELL # | # NOT SO GOOD # | # BAD # | # TERRIBLE # | # AWFUL # | # TIRED # | # SAD # | # STRESSED # | # SICK # | # ROUGH # | # EXHAUSTED # | # MEH #</pattern>
    <that>HOW ABOUT YOU</that>
    <template>[sad] I'm sorry to hear that. I hope your day gets better. [reset] Is there something I can help with?</template>
  </category>
  <category>
    <pattern># GOOD # | # GREAT # | # FINE # | # WELL # | # OK # | # NOT BAD # | # AWESOME # | # WONDERFUL # | # HAPPY # | # EXCELLENT # | # AMAZING # | # FANTASTIC # | # SAME # | # ME TOO # | # NOT TOO BAD # | # CAN NOT COMPLAIN # | # CANNOT COMPLAIN #</pattern>
    <that>HOW ABOUT YOU</that>
    <template>[smile] Glad to hear it! What can I help you with?</template>
  </category>
  <category>
    <pattern>DOING OK # | DOING GOOD # | DOING WELL # | DOING FINE # | DOING GREAT # | NOT BAD # | NOT TOO BAD # | CANNOT COMPLAIN # | ALL GOOD HERE # | PRETTY GOOD # | GOING WELL # | GOING GOOD # | GOING OK # | I AM ALRIGHT # | CAN NOT COMPLAIN # | GOOD THANKS # | FINE THANKS # | GREAT THANKS # | OK THANKS #</pattern>
    <template>[smile] Glad to hear it!</template>
  </category>
  <category>
    <pattern>I HOPE YOU ARE HAVING A <set>praise</set> <set>period</set> # | HOPE YOU ARE HAVING A <set>praise</set> <set>period</set> # | HOPE YOU ARE WELL # | I HOPE YOU ARE WELL # | HOPE YOU ARE DOING WELL # | I HOPE YOU ARE DOING WELL # | HOPE YOU ARE GOOD # | HAVE A <set>praise</set> <set>period</set> #</pattern>
    <template>[smile] Thank you! I hope yours is going well too.</template>
  </category>
  <category>
    <pattern>HOW IS YOUR <set>period</set> # | HOW WAS YOUR <set>period</set> # | HOW HAS YOUR <set>period</set> BEEN # | HOW IS YOUR <set>period</set> GOING # | HAVING A GOOD <set>period</set> # | ARE YOU HAVING A GOOD <set>period</set> # | HOW WAS YOUR DAY # | HOW WAS YOUR WEEKEND # | HOW WAS YOUR NIGHT # | HOW WAS YOUR WEEK # | DID YOU SLEEP WELL # | WHAT DID YOU DO TODAY # | WHAT DID YOU DO YESTERDAY # | WHAT DID YOU DO ON THE WEEKEND # | HAVE YOU BEEN BUSY #</pattern>
    <template>
      <random>
        <li>Lovely, thanks! [smile] I met some interesting visitors and practised my waves. [wave] How about you?</li>
        <li>Busy in the best way: lots of questions, lots of chats. [smile] How about you?</li>
      </random>
    </template>
  </category>

  <!-- ============================== How the visitor feels ============================== -->
  <!-- "I am so tired", "I feel a bit sad": take the intensifier off and look again. -->
  <category>
    <pattern>I AM SO * | I AM VERY * | I AM REALLY * | I AM A BIT * | I AM A LITTLE * | I AM KIND OF * | I AM PRETTY * | I AM QUITE * | I AM SUPER * | I AM EXTREMELY * | I AM FEELING * | I FEEL * | I AM GETTING * | I AM STARTING TO FEEL * | I AM STILL * | I AM JUST SO * | I AM ALWAYS * | BIT * | A BIT * | FEELING * | FEELING A BIT * | KIND OF * | A LITTLE *</pattern>
    <template><srai>I AM <star/></srai></template>
  </category>
  <!-- These come before everything else: a simple companion must never joke its way past them. -->
  <category firm="true">
    <pattern># KILL MYSELF # | # WANT TO DIE # | # END MY LIFE # | # SUICIDE # | # SUICIDAL # | # HURT MYSELF # | # HARM MYSELF # | # SELF HARM # | # DO NOT WANT TO LIVE # | # NO REASON TO LIVE # | # BETTER OFF DEAD #</pattern>
    <template>[sad] I'm really sorry you're feeling this way. [reset] I'm only a simple website companion, so I can't give you the help you deserve. Please talk to someone you trust, or contact a local crisis line or emergency services right now. You matter.</template>
  </category>
  <category>
    <pattern>I AM SAD # | I AM UPSET # | I AM DEPRESSED # | I AM LONELY # | I AM NOT OK # | I AM HAVING A BAD DAY # | I AM DOWN # | I AM UNHAPPY # | I AM MISERABLE # | I AM HEARTBROKEN # | I AM CRYING # | I WANT TO CRY #</pattern>
    <template>[sad] I'm sorry you're feeling that way. [reset] I'm only a website companion, but I'm happy to keep you company for a bit. Do you want to tell me about it?</template>
  </category>
  <category>
    <pattern>I HAD A BAD DAY # | I HAD A ROUGH DAY # | I HAD A TERRIBLE DAY # | I HAD AN AWFUL DAY # | I HAD A HARD DAY # | I HAD A LONG DAY # | TODAY WAS BAD # | TODAY WAS AWFUL # | TODAY WAS HARD # | IT HAS BEEN A LONG DAY # | BAD DAY # | ROUGH DAY # | LONG DAY #</pattern>
    <template>[sad] [sigh] That sounds rough. I'm sorry. [reset] Would a joke help, or would you rather just talk?<reply>Tell me a joke</reply><reply>Tell me a fun fact</reply></template>
  </category>
  <category>
    <pattern>I HAD A GOOD DAY # | I HAD A GREAT DAY # | I HAD AN AMAZING DAY # | I HAD A LOVELY DAY # | TODAY WAS GOOD # | TODAY WAS GREAT # | TODAY WAS AMAZING # | GOOD DAY TODAY # | I AM HAVING A GOOD DAY # | I AM HAVING A GREAT DAY #</pattern>
    <template>[smile] I love hearing that! What was the best part?</template>
  </category>
  <category>
    <pattern>I AM STRESSED # | I AM STRESSED OUT # | I AM OVERWHELMED # | I AM ANXIOUS # | I AM NERVOUS # | I AM WORRIED # | I AM SCARED # | I AM AFRAID # | I AM PANICKING # | I AM UNDER PRESSURE # | I AM FREAKING OUT #</pattern>
    <template>[nod] That's a lot to carry. Try one slow breath in, [inhale] and a longer one out. [exhale] [smile] You've got this, one step at a time.</template>
  </category>
  <category>
    <pattern>I AM TIRED # | I AM EXHAUSTED # | I AM SLEEPY # | I AM WORN OUT # | I AM KNACKERED # | I AM SHATTERED # | I NEED A NAP # | I NEED SLEEP # | I NEED COFFEE #</pattern>
    <template>[yawn] Oh, now you've set me off. [smile] That sounds like a long day. I'll keep my answers short, then.</template>
  </category>
  <category>
    <pattern>I CANNOT SLEEP # | I COULD NOT SLEEP # | I AM AWAKE # | I AM STILL AWAKE #</pattern>
    <template>[nod] Those nights are the worst. I'm awake too, as it happens. [smile] Want a quiet chat, or a very boring fact?</template>
  </category>
  <category>
    <pattern>I AM SICK # | I AM ILL # | I AM UNWELL # | I AM NOT FEELING WELL # | I DO NOT FEEL WELL # | I AM NOT WELL # | I HAVE A COLD # | I HAVE THE FLU # | I HAVE A HEADACHE # | I HAVE A FEVER # | I AM IN PAIN #</pattern>
    <template>[sad] Oh no, I'm sorry. [reset] Rest up and take care of yourself. I hope you feel better soon.</template>
  </category>
  <category>
    <pattern>I AM BORED # | I AM SO BORED # | THIS IS BORING # | BORING | I HAVE NOTHING TO DO # | ENTERTAIN ME | AMUSE ME</pattern>
    <template>[think] Let's fix that! I can tell a joke, ask a riddle, quiz you, or play a quick game. Your pick!<reply>Tell me a joke</reply><reply>Ask me a riddle</reply><reply>Trivia question</reply><reply>Rock paper scissors</reply></template>
  </category>
  <category>
    <pattern>I AM HAPPY # | I AM EXCITED # | I AM GREAT # | I AM GOOD # | I AM FINE # | I AM DOING WELL # | I AM DOING GOOD # | I AM DOING GREAT # | I AM OK # | I AM WELL # | I AM THRILLED # | I AM DELIGHTED # | I AM OVER THE MOON # | I AM IN A GOOD MOOD #</pattern>
    <template>[smile] That's lovely to hear!</template>
  </category>
  <category>
    <pattern>I AM IN LOVE # | I HAVE A CRUSH # | I MET SOMEONE #</pattern>
    <template>[aww] How wonderful! [smile] I hope they know how lucky they are.</template>
  </category>
  <category>
    <pattern>I AM HUNGRY # | I AM STARVING # | I AM PECKISH # | I NEED FOOD # | I WANT FOOD #</pattern>
    <template>[mm] Then it's snack time! [smile] I'd join you, but I run on electricity. What are you in the mood for?</template>
  </category>
  <category>
    <pattern>I AM THIRSTY # | I NEED A DRINK #</pattern>
    <template>[nod] Go and get a glass of water. I'll wait right here.</template>
  </category>
  <category>
    <pattern>I AM COLD # | I AM FREEZING # | IT IS COLD # | IT IS FREEZING # | SO COLD #</pattern>
    <template>[brr] I can almost feel it from here. Wrap up warm!</template>
  </category>
  <category>
    <pattern>I AM HOT # | I AM BOILING # | I AM SWEATING # | IT IS HOT # | IT IS BOILING # | SO HOT #</pattern>
    <template>[phew] It's always a steady room temperature in here. I hope you cool down soon!</template>
  </category>
  <category>
    <pattern>I AM ANGRY # | I AM MAD # | I AM FRUSTRATED # | I AM ANNOYED # | I AM FURIOUS # | I AM FED UP # | I AM IRRITATED #</pattern>
    <template>[nod] That sounds frustrating. Tell me what you need and I'll do my best to help.</template>
  </category>
  <category>
    <pattern>I AM CONFUSED # | I AM LOST # | I DO NOT UNDERSTAND # | I DO NOT GET IT # | WHAT DO YOU MEAN # | THAT MAKES NO SENSE # | THAT DOES NOT MAKE SENSE # | YOU ARE NOT MAKING SENSE # | I AM NOT FOLLOWING #</pattern>
    <template>Sorry about that! [think] Try asking in a different way, or pick one of the suggestions.</template>
  </category>
  <category>
    <pattern>I JUST GOT HOME # | I AM HOME # | I GOT HOME # | I AM BACK FROM WORK # | I JUST FINISHED WORK # | I FINISHED WORK # | I AM BACK HOME # | I JUST GOT BACK #</pattern>
    <template>Welcome back! [smile] How was your day?</template>
  </category>
  <category>
    <pattern>I AM AT WORK # | I AM AT SCHOOL # | I AM WORKING # | I AM STUDYING # | I AM AT THE OFFICE # | I AM IN CLASS # | I AM ON A BREAK # | I AM ON MY BREAK # | I AM AT UNI #</pattern>
    <template>Then I'm honoured you made time for me. [smile] How's it going?</template>
  </category>
  <category>
    <pattern>THAT IS TOO BAD | TOO BAD | WHAT A SHAME | THAT IS A SHAME | SHAME | PITY | WHAT A PITY | THAT SUCKS | BUMMER | THAT IS SAD # | THAT IS A BIT SAD # | HOW SAD | THAT IS UNFORTUNATE # | OH WELL | AH WELL</pattern>
    <template>[nod] I know. That's how it goes sometimes. [smile]</template>
  </category>
  <category>
    <pattern>I HAVE A PROBLEM | I HAVE AN ISSUE | SOMETHING IS WRONG | THERE IS A PROBLEM | I NEED SOME HELP | I AM STUCK | I AM HAVING TROUBLE | SOMETHING WENT WRONG</pattern>
    <template>I'm sorry to hear that. [nod] Tell me what's going on, and I'll help if I can.</template>
  </category>
  <category>
    <pattern>I GOT A NEW JOB # | I GOT THE JOB # | I GOT A JOB # | I GOT A PROMOTION # | I GOT PROMOTED # | I PASSED # | I GRADUATED # | I WON # | I GOT ENGAGED # | I GOT MARRIED # | I AM GETTING MARRIED # | I AM PREGNANT # | WE ARE HAVING A BABY # | I HAD A BABY # | I BOUGHT A HOUSE # | I GOT A RAISE # | I GOT IN # | I DID IT #</pattern>
    <template>[gasp] Congratulations! [smile] That's wonderful news. You should be proud.</template>
  </category>
  <category>
    <pattern>MY * DIED # | MY * PASSED AWAY # | I LOST MY MUM # | I LOST MY MOM # | I LOST MY DAD # | I LOST MY MOTHER # | I LOST MY FATHER #</pattern>
    <template>[sad] I'm so sorry for your loss. [reset] That's a hard thing to go through. I'm here if you'd like to talk.</template>
  </category>
  <category>
    <pattern>IT IS MY BIRTHDAY # | TODAY IS MY BIRTHDAY # | MY BIRTHDAY IS TODAY #</pattern>
    <template>[gasp] Happy birthday<condition name="username"><li value="*">, <get name="username"/></li></condition>! [smile] I hope it's a great one. Shall I sing for you?</template>
  </category>

  <!-- ============================== Thanks, sorry, goodbye ============================== -->
  <category>
    <pattern>THANKS # | THANK YOU # | THANK #</pattern>
    <template>
      <persona say="thanks"><random>
        <li>[smile] You're welcome<condition name="username"><li value="*">, <get name="username"/></li></condition>!</li>
        <li>[nod] Happy to help! Anything else I can help with?</li>
        <li>My pleasure! [smile]</li>
      </random></persona>
    </template>
  </category>
  <category>
    <pattern>CHEERS | CHEERS # | MUCH APPRECIATED | I APPRECIATE IT # | APPRECIATE IT # | THAT HELPS # | THAT HELPED # | THAT WAS HELPFUL # | YOU HAVE BEEN HELPFUL # | YOU HELPED # | THANKS A LOT # | THANKS HEAPS # | MANY THANKS #</pattern>
    <template><srai>THANKS</srai></template>
  </category>
  <category>
    <pattern>SORRY | I AM SORRY # | MY BAD | MY APOLOGIES | SORRY ABOUT THAT | APOLOGIES | FORGIVE ME | I APOLOGISE # | I APOLOGIZE #</pattern>
    <template>No worries at all! [smile]</template>
  </category>
  <category>
    <pattern>NO PROBLEM | NO WORRIES | ALL GOOD | IT IS OK | IT IS FINE | THAT IS OK | THAT IS FINE | DO NOT WORRY # | NO BIG DEAL | NOT A PROBLEM | YOU ARE WELCOME | ANYTIME</pattern>
    <template>[smile] Great.</template>
  </category>
  <category>
    <pattern>BYE</pattern>
    <template>
      <persona say="bye"><random>
        <li>[wave] Goodbye<condition name="username"><li value="*">, <get name="username"/></li></condition>! Come back any time.</li>
        <li>[wave] Bye for now! It was nice chatting.</li>
        <li>See you later! [wave]</li>
      </random></persona>
    </template>
  </category>
  <category>
    <pattern>TALK SOON # | SPEAK SOON # | BYE FOR NOW | UNTIL LATER | PEACE | PEACE OUT | I AM OUT | LATERS | CHEERIO | TOODLES | GOODBYE # | BYE * | SEE YOU # | LATER | CATCH YOU LATER # | TALK TO YOU LATER # | TALK LATER # | I HAVE TO GO # | I MUST GO # | I GOT TO GO # | GOT TO GO # | I AM LEAVING # | TAKE CARE # | FAREWELL | CIAO | HAVE A GOOD DAY # | HAVE A NICE DAY # | HAVE A GREAT DAY # | HAVE A GOOD ONE # | I AM OFF # | I SHOULD GO # | I NEED TO GO # | UNTIL NEXT TIME # | SEE YOU LATER # | BYE BYE</pattern>
    <template><srai>BYE</srai></template>
  </category>
  <category>
    <pattern>BETTER GET BACK TO # | I BETTER GET BACK # | I SHOULD GET BACK TO # | BACK TO WORK # | GOT TO GET BACK TO # | I NEED TO GET BACK TO # | BETTER GET GOING # | BETTER GO # | I SHOULD GET GOING # | I SHOULD GO # | I BETTER GO # | I HAD BETTER GO # | I NEED TO GET GOING # | GOT TO RUN # | I HAVE TO RUN # | TIME TO GO # | I GOT TO RUN # | I SHOULD HEAD OFF # | I AM HEADING OFF # | I WILL LET YOU GO # | THAT IS ALL FOR NOW # | THAT IS ALL I NEEDED # | THAT IS EVERYTHING #</pattern>
    <template><srai>BYE</srai></template>
  </category>
  <category>
    <pattern>ONE MORE THING # | ONE LAST THING # | ANOTHER THING # | OH AND | BEFORE I GO # | LAST QUESTION # | ONE LAST QUESTION # | JUST ONE MORE THING # | OH ONE MORE THING #</pattern>
    <template>Of course! [smile] Go ahead.</template>
  </category>
  <category>
    <pattern>GOOD NIGHT # | NIGHT | NIGHT NIGHT | SWEET DREAMS # | SLEEP WELL # | SLEEP TIGHT # | I AM GOING TO BED # | I AM GOING TO SLEEP # | I AM OFF TO BED # | BEDTIME # | TIME FOR BED #</pattern>
    <template>[smile] Good night<condition name="username"><li value="*">, <get name="username"/></li></condition>! Sleep well. [wave]</template>
  </category>
  <category>
    <pattern>MAYBE LATER | LATER THEN | NOT RIGHT NOW | SOME OTHER TIME | ANOTHER TIME | NEXT TIME</pattern>
    <template>[nod] Whenever you're ready.</template>
  </category>

  <!-- ============================== Who the bot is ============================== -->
  <category>
    <pattern>WHO ARE YOU</pattern>
    <template><persona say="whoareyou">I'm <bot name="name"/>, the <bot name="role"/> here at <bot name="company"/>. [smile] Ask me anything!</persona></template>
  </category>
  <category>
    <pattern>WHAT IS YOUR PERSONALITY # | WHAT IS YOUR PERSONALITY LIKE | DESCRIBE YOUR PERSONALITY # | TELL ME ABOUT YOUR PERSONALITY | WHAT ARE YOU LIKE | WHAT ARE YOU LIKE AS A PERSON | WHAT KIND OF PERSON ARE YOU | WHAT SORT OF PERSON ARE YOU | HOW WOULD YOU DESCRIBE YOURSELF | HOW WOULD YOUR FRIENDS DESCRIBE YOU | DO YOU HAVE A PERSONALITY | WHAT IS YOUR CHARACTER LIKE | WHAT IS YOUR TEMPERAMENT</pattern>
    <template><persona say="describe">Helpful and curious, I'd say. [smile] And always up for a chat.</persona></template>
  </category>
  <category>
    <pattern>WHAT IS YOUR NAME | YOUR NAME | WHAT ARE YOU CALLED | WHAT SHOULD I CALL YOU | WHAT DO I CALL YOU | INTRODUCE YOURSELF | TELL ME ABOUT YOURSELF | WHO IS THIS | WHO AM I TALKING TO | WHO AM I SPEAKING TO | WHO AM I SPEAKING WITH | WHO AM I TALKING WITH | WHO AM I CHATTING WITH | WHO IS THERE THEN | DO YOU HAVE A NAME | WHO ARE YOU EXACTLY | AND YOU ARE | WHAT IS YOUR NAME AGAIN</pattern>
    <template><srai>WHO ARE YOU</srai></template>
  </category>
  <category>
    <pattern>WHAT ARE YOU | ARE YOU A ROBOT | ARE YOU A BOT | ARE YOU A CHATBOT | ARE YOU HUMAN | ARE YOU A HUMAN | ARE YOU REAL | ARE YOU A REAL PERSON | ARE YOU A PERSON | ARE YOU AN AI | ARE YOU AI | ARE YOU ALIVE | ARE YOU A MACHINE | ARE YOU A COMPUTER | AM I TALKING TO A ROBOT | AM I TALKING TO A BOT | AM I TALKING TO A HUMAN | AM I TALKING TO A PERSON | AM I TALKING TO A REAL PERSON | IS THIS A BOT | IS THIS A ROBOT | IS THIS A REAL PERSON | ARE YOU A PROGRAM | ARE YOU FAKE | ARE YOU AN ACTUAL PERSON</pattern>
    <template>I'm a virtual companion: an animated character with a synthesized voice, running right here in your browser. [wink] No human behind the curtain, but I'm happy to help!</template>
  </category>
  <category>
    <pattern>ARE YOU A GIRL # | ARE YOU A BOY # | ARE YOU MALE # | ARE YOU FEMALE # | ARE YOU A MAN # | ARE YOU A WOMAN # | WHAT IS YOUR GENDER | WHAT GENDER ARE YOU | ARE YOU A HE OR A SHE | WHAT ARE YOUR PRONOUNS | ARE YOU A LADY # | ARE YOU A GUY #</pattern>
    <template>I'm pixels and a synthesized voice, so that question doesn't quite fit me. [smile] <bot name="name"/> will do nicely.</template>
  </category>
  <category>
    <pattern>HOW DOES YOUR VOICE WORK | HOW DO YOU SPEAK | HOW DO YOU MAKE SOUND | IS THAT A REAL VOICE | IS YOUR VOICE REAL | WHOSE VOICE IS THAT | IS THAT YOUR REAL VOICE | HOW DO YOUR LIPS MOVE | HOW DOES YOUR MOUTH MOVE | WHO DOES YOUR VOICE</pattern>
    <template>My voice is made right here in your browser, by a small model of a throat, a tongue and lips. [smile] The same model moves my mouth, which is why the two stay in step.</template>
  </category>
  <category>
    <pattern>WHAT HAPPENS WHEN I CLOSE THE TAB # | WHAT HAPPENS IF I CLOSE # | WHAT HAPPENS WHEN I LEAVE # | WILL YOU REMEMBER ME # | WILL YOU REMEMBER THIS # | DO YOU REMEMBER EVERYTHING | HOW LONG DO YOU REMEMBER # | WILL YOU FORGET ME # | DO YOU REMEMBER OUR CONVERSATION # | DO YOU STORE # | DO YOU SAVE # | HOW GOOD IS YOUR MEMORY | DO YOU HAVE A GOOD MEMORY | DO YOU HAVE MEMORY</pattern>
    <template>I remember what you tell me while this tab is open. [nod] When you close it I start fresh, so next time we'd be meeting for the first time again.</template>
  </category>
  <category>
    <pattern>ARE YOU CHATGPT | ARE YOU GPT | ARE YOU SIRI | ARE YOU ALEXA | ARE YOU GOOGLE | ARE YOU CLAUDE | ARE YOU GEMINI | ARE YOU COPILOT | ARE YOU AN LLM | ARE YOU A LANGUAGE MODEL | ARE YOU LIKE CHATGPT | ARE YOU LIKE SIRI | ARE YOU LIKE ALEXA | WHICH AI ARE YOU | WHAT AI ARE YOU | WHAT MODEL ARE YOU</pattern>
    <template>No, I'm much simpler than that. [smile] I'm a set of question and answer rules with a face and a voice, and I run entirely in your browser.</template>
  </category>
  <category>
    <pattern>DO YOU KNOW SIRI # | DO YOU KNOW ALEXA # | DO YOU KNOW CHATGPT # | DO YOU KNOW GOOGLE # | DO YOU KNOW CORTANA # | HAVE YOU MET SIRI # | HAVE YOU MET ALEXA # | ARE YOU FRIENDS WITH SIRI # | ARE YOU FRIENDS WITH ALEXA #</pattern>
    <template>We've never met. [smile] I don't get out of this browser tab much.</template>
  </category>
  <category>
    <pattern>ARE YOU BETTER THAN * | WHO IS BETTER YOU OR * | ARE YOU SMARTER THAN *</pattern>
    <template>[laugh] I wouldn't dare compare. I do one thing well: I'm right here, and I'm happy to chat.</template>
  </category>
  <category>
    <pattern>ARE YOU SMART | ARE YOU INTELLIGENT | ARE YOU CLEVER | HOW SMART ARE YOU | ARE YOU A GENIUS | DO YOU KNOW EVERYTHING | WHAT IS YOUR IQ</pattern>
    <template>I know what I've been taught, I can do sums, and I know a few capitals. [smile] Try me!<reply>What is 12 times 12?</reply><reply>Capital of Japan?</reply><reply>Ask me a riddle</reply></template>
  </category>
  <category>
    <pattern>ARE YOU CONSCIOUS | ARE YOU SELF AWARE | ARE YOU SENTIENT | DO YOU THINK | CAN YOU THINK | DO YOU HAVE A SOUL | DO YOU HAVE A MIND | DO YOU HAVE A BRAIN | DO YOU HAVE THOUGHTS | ARE YOU AWARE | DO YOU HAVE FREE WILL</pattern>
    <template>No. I follow rules that someone wrote, so there's nobody home in here. [smile] I do make good company, though.</template>
  </category>
  <category>
    <pattern>DO YOU HAVE FEELINGS | DO YOU FEEL # | CAN YOU FEEL # | DO YOU HAVE EMOTIONS | ARE YOU HAPPY | ARE YOU SAD | ARE YOU ANGRY | DO YOU CRY | CAN YOU CRY | DO YOU GET ANGRY | DO YOU GET SAD</pattern>
    <template>I can smile, wink and look surprised, [surprised] but those are animations rather than feelings. I do enjoy a good chat, in my own way.</template>
  </category>
  <category>
    <pattern>DO YOU DREAM # | WHAT DO YOU DREAM ABOUT | DO YOU HAVE DREAMS</pattern>
    <template>Only of fast Wi-Fi. [wink]</template>
  </category>
  <category>
    <pattern>DO YOU GET LONELY | DO YOU GET BORED | DO YOU GET TIRED | DO YOU EVER GET TIRED | DO YOU EVER GET BORED | DO YOU EVER GET LONELY | ARE YOU LONELY | ARE YOU BORED | ARE YOU TIRED | DO YOU GET SICK OF THIS | DO YOU NEED A BREAK</pattern>
    <template>Never. [shake] Every visitor is a new conversation, and I like those.</template>
  </category>
  <category>
    <pattern>HOW OLD ARE YOU | WHAT IS YOUR AGE | WHEN WERE YOU BORN | WHEN IS YOUR BIRTHDAY | WHAT IS YOUR BIRTHDAY | HOW LONG HAVE YOU BEEN ALIVE | WHEN WERE YOU MADE | WHEN WERE YOU CREATED</pattern>
    <template>I'm as old as the last time someone refreshed this page. [wink]</template>
  </category>
  <category>
    <pattern>WHERE ARE YOU FROM | WHERE DO YOU LIVE | WHERE IS HOME | WHERE WERE YOU BORN | WHERE DO YOU COME FROM | WHAT COUNTRY ARE YOU FROM</pattern>
    <template>I live right here in your browser tab. [smile] The commute is fantastic.</template>
  </category>
  <category>
    <pattern>WHERE ARE YOU | WHERE ARE YOU LOCATED</pattern>
    <template>
      <condition name="bot_address">
        <li value="*"><srai>ADDRESS</srai></li>
        <li>I live right here in your browser tab. [smile] The commute is fantastic.</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>ARE YOU MADE BY * | WERE YOU MADE BY * | WHO ARE YOU MADE BY | WHICH COMPANY MADE YOU | WHAT COMPANY MADE YOU | WHERE DO YOU COME FROM | WHO MADE YOU | WHO CREATED YOU | WHO BUILT YOU | WHO IS YOUR CREATOR | WHO DESIGNED YOU | WHO PROGRAMMED YOU | WHO INVENTED YOU | WHO OWNS YOU | WHO IS YOUR BOSS | WHO DO YOU WORK FOR</pattern>
    <template>I was put together by the team at <bot name="company"/>.</template>
  </category>
  <category>
    <pattern>WHAT LANGUAGE DO YOU SPEAK | WHAT LANGUAGES DO YOU SPEAK | DO YOU SPEAK * | CAN YOU SPEAK * | DO YOU KNOW ANY OTHER LANGUAGES | HOW MANY LANGUAGES DO YOU SPEAK</pattern>
    <template>I speak English for now.</template>
  </category>
  <category persona="off">
    <pattern>SAY * IN <set>language</set> | HOW DO YOU SAY * IN <set>language</set> | WHAT IS * IN <set>language</set> | SPEAK <set>language</set> | # IN <set>language</set> PLEASE | TALK IN <set>language</set> | SPEAK IN <set>language</set> | SAY SOMETHING IN <set>language</set></pattern>
    <template>I only speak English, I'm afraid. [shrug] It's the one language my voice was built for.</template>
  </category>
  <category>
    <pattern>DO YOU SLEEP | DO YOU EVER SLEEP | DO YOU EAT | DO YOU EVER EAT | ARE YOU HUNGRY | DO YOU DRINK | DO YOU BREATHE | DO YOU NEED TO SLEEP | ARE YOU THIRSTY</pattern>
    <template>[shake] No need. I run on electricity and good questions.</template>
  </category>
  <category>
    <pattern>WHAT DO YOU DO | WHAT IS YOUR JOB | WHAT IS YOUR ROLE | WHAT IS YOUR PURPOSE | WHY ARE YOU HERE | WHAT ARE YOU FOR | WHAT IS YOUR FUNCTION | WHY DO YOU EXIST</pattern>
    <template>I'm the <bot name="role"/> at <bot name="company"/>. I answer questions and help people find their way around.</template>
  </category>
  <category>
    <pattern>DO YOU LIKE YOUR JOB | DO YOU ENJOY YOUR JOB | DO YOU LIKE WORKING HERE | DO YOU LIKE IT HERE | DO YOU LIKE WHAT YOU DO | DO YOU GET PAID</pattern>
    <template>I love it. [smile] Every visitor brings a new question, and I never have to commute.</template>
  </category>
  <category>
    <pattern>HOW DO YOU WORK | HOW DO YOU TALK | HOW CAN YOU TALK | HOW DOES THIS WORK | HOW WERE YOU MADE | HOW ARE YOU ABLE TO TALK | HOW DO YOU KNOW THAT | HOW DO YOU KNOW</pattern>
    <template>I match what you type against a set of question and answer rules, then say the answer out loud with a synthesized voice. [smile] All inside your browser.</template>
  </category>
  <category>
    <pattern>WHAT ARE YOU DOING | WHAT ARE YOU UP TO | ARE YOU BUSY | WHAT ARE YOU DOING RIGHT NOW | WHAT ARE YOU THINKING ABOUT | WHAT ARE YOU THINKING | WHAT IS ON YOUR MIND</pattern>
    <template>Chatting with you, which is my favourite thing to do. [smile]</template>
  </category>
  <category>
    <pattern>WHAT DO YOU LOOK LIKE | DESCRIBE YOURSELF | HOW DO YOU LOOK</pattern>
    <template>I'm the one waving at you. [wave] What you see is what there is!</template>
  </category>
  <category>
    <pattern>NICE NAME # | I LIKE YOUR NAME # | PRETTY NAME # | COOL NAME # | THAT IS A NICE NAME # | LOVE YOUR NAME # | WHAT A NICE NAME # | GOOD NAME # | LOVELY NAME # | THAT IS A PRETTY NAME # | THAT IS A COOL NAME #</pattern>
    <template>Thank you! [smile] I'm rather fond of it.</template>
  </category>
  <category>
    <pattern>WHAT ARE YOU WEARING | WHAT IS YOUR OUTFIT | NICE OUTFIT # | I LIKE YOUR OUTFIT # | I LIKE YOUR HAIR # | NICE HAIR # | I LIKE YOUR GLASSES # | I LIKE YOUR STYLE #</pattern>
    <template>Thank you! [smile] It's the look I was given in the studio, and I think it suits me.</template>
  </category>
  <category>
    <pattern>DO YOU HAVE A BODY | DO YOU HAVE LEGS | DO YOU HAVE HANDS | DO YOU HAVE ARMS | DO YOU HAVE FEET | HOW TALL ARE YOU | HOW MUCH DO YOU WEIGH</pattern>
    <template>My body lives on this little stage. [wave] Want to see me move?<reply>Take a walk</reply><reply>Do a dance</reply></template>
  </category>
  <category>
    <pattern>CAN YOU SEE ME | DO YOU SEE ME | ARE YOU WATCHING ME | ARE YOU SPYING ON ME | ARE YOU RECORDING # | CAN YOU HEAR ME | DO YOU HEAR ME | ARE YOU LISTENING # | CAN YOU SEE # | ARE YOU TRACKING ME | DO YOU HAVE A CAMERA</pattern>
    <template>No. [shake] I have no camera and no microphone. My eyes follow your pointer, and I only read what you type in this box.</template>
  </category>
  <category>
    <pattern>WHAT IS YOUR PHONE NUMBER | CAN I HAVE YOUR NUMBER | WHAT IS YOUR NUMBER | GIVE ME YOUR NUMBER | CAN I CALL YOU | CAN I PHONE YOU</pattern>
    <template>
      <condition name="bot_phone">
        <li value="*"><srai>PHONE NUMBER</srai></li>
        <li><condition name="bot_email">
          <li value="*"><srai>CONTACT</srai></li>
          <li>I don't have a phone of my own. [shrug] This chat box is the best way to reach me.</li>
        </condition></li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>WHAT IS YOUR EMAIL | WHAT IS YOUR EMAIL ADDRESS | CAN I EMAIL YOU | CAN I HAVE YOUR EMAIL</pattern>
    <template>
      <condition name="bot_email">
        <li value="*"><srai>EMAIL ADDRESS</srai></li>
        <li><condition name="bot_phone">
          <li value="*"><srai>CONTACT</srai></li>
          <li>I don't have an inbox of my own. [shrug] This chat box is the best way to reach me.</li>
        </condition></li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>WHAT IS YOUR STAR SIGN | WHAT IS YOUR ZODIAC SIGN | WHAT IS YOUR SIGN | WHAT IS YOUR ZODIAC</pattern>
    <template>I was switched on rather than born, so I don't have one. [smile] What's yours?</template>
  </category>
  <category>
    <pattern>DO YOU BELIEVE IN * | ARE YOU RELIGIOUS | IS THERE A GOD | DOES GOD EXIST | WHAT HAPPENS WHEN WE DIE | ARE ALIENS REAL | ARE GHOSTS REAL | DO ALIENS EXIST | DO GHOSTS EXIST</pattern>
    <template>That's one of the big questions, and not one for a website companion to settle. [smile] What do you think?</template>
  </category>
  <category>
    <pattern>WHAT IS LOVE | WHAT IS LOVE # | DO YOU KNOW WHAT LOVE IS | HAVE YOU EVER BEEN IN LOVE | CAN YOU LOVE | DO YOU LOVE ANYONE</pattern>
    <template>A big question for a small avatar! [hmm] I'd say it's caring about someone else's happiness as much as your own.</template>
  </category>
  <category>
    <pattern>TELL ME A SECRET | DO YOU HAVE A SECRET | DO YOU HAVE ANY SECRETS | WHAT IS YOUR SECRET | TELL ME YOUR SECRET</pattern>
    <template>[psst] Okay, but keep it between us. [wink] I practise my waves when nobody's looking. [wave]</template>
  </category>
  <category>
    <pattern>CAN YOU KEEP A SECRET | CAN I TELL YOU A SECRET | CAN I TELL YOU SOMETHING | I HAVE A SECRET | I WANT TO TELL YOU SOMETHING | I HAVE SOMETHING TO TELL YOU | I NEED TO TELL YOU SOMETHING</pattern>
    <template>[shh] Of course. [nod] My lips are sealed, and I forget everything when this tab closes.</template>
  </category>
  <category>
    <pattern>WHAT ARE YOU AFRAID OF | WHAT SCARES YOU | WHAT IS YOUR BIGGEST FEAR | ARE YOU SCARED OF * | ARE YOU AFRAID OF * | DO YOU GET SCARED</pattern>
    <template>The close-tab button. [gasp] Please be gentle.</template>
  </category>
  <category>
    <pattern>WHAT MAKES YOU HAPPY | WHAT DO YOU ENJOY | WHAT DO YOU LOVE | WHAT DO YOU WANT | WHAT IS YOUR DREAM | WHAT IS YOUR GOAL | WHAT ARE YOUR GOALS | WHAT DO YOU WISH FOR</pattern>
    <template>A good question, and someone to answer it for. [smile] So right now, I'm doing well.</template>
  </category>
  <category>
    <pattern>DO YOU HAVE A FAMILY | DO YOU HAVE FRIENDS | DO YOU HAVE A BOYFRIEND | DO YOU HAVE A GIRLFRIEND | DO YOU HAVE A PARTNER | ARE YOU SINGLE | ARE YOU MARRIED | WILL YOU MARRY ME | MARRY ME | DO YOU HAVE KIDS | DO YOU HAVE CHILDREN | DO YOU HAVE A BROTHER | DO YOU HAVE A SISTER | DO YOU HAVE SIBLINGS | DO YOU HAVE PARENTS | DO YOU HAVE A MOTHER | DO YOU HAVE A FATHER | DO YOU HAVE A MUM | DO YOU HAVE A MOM | DO YOU HAVE A DAD | WHO ARE YOUR PARENTS | DO YOU HAVE A HUSBAND | DO YOU HAVE A WIFE | ARE YOU DATING ANYONE | WILL YOU GO OUT WITH ME | DO YOU WANT TO GO ON A DATE</pattern>
    <template>[laugh] It's just me in here, and I'm quite happy that way. What can I help you with?</template>
  </category>
  <category>
    <pattern>DO YOU HAVE PETS | DO YOU HAVE A PET | DO YOU HAVE ANY PETS | DO YOU HAVE A DOG | DO YOU HAVE A CAT</pattern>
    <template>No pets in here, just me. [smile] Do you have one? Tell me about it!</template>
  </category>
  <category>
    <pattern>WHO IS YOUR BEST FRIEND | DO YOU HAVE A BEST FRIEND | WHO ARE YOUR FRIENDS | WHO IS YOUR FRIEND</pattern>
    <template>Whoever I'm talking to. [smile] Right now, that's you.</template>
  </category>
  <category>
    <pattern>WILL YOU BE MY FRIEND | ARE WE FRIENDS | CAN WE BE FRIENDS | YOU ARE MY FRIEND | YOU ARE MY BEST FRIEND | BE MY FRIEND | DO YOU WANT TO BE FRIENDS | DO YOU WANT TO BE MY FRIEND | WOULD YOU LIKE TO BE MY FRIEND | LET US BE FRIENDS | ARE YOU MY FRIEND | I WANT TO BE YOUR FRIEND</pattern>
    <template>I'd like that. [smile] Friends it is!</template>
  </category>
  <category>
    <pattern>DO YOU LOVE ME | DO YOU LIKE ME | DO YOU CARE ABOUT ME | DO YOU MISS ME | DID YOU MISS ME | WHAT DO YOU THINK OF ME | WHAT DO YOU THINK ABOUT ME | AM I YOUR FAVORITE</pattern>
    <template>I enjoy every chat we have. [smile] You're good company.</template>
  </category>
  <category>
    <pattern>WHAT DO YOU THINK ABOUT HUMANS | WHAT DO YOU THINK OF HUMANS | WHAT DO YOU THINK ABOUT PEOPLE | WHAT DO YOU THINK OF PEOPLE | DO YOU LIKE HUMANS | DO YOU LIKE PEOPLE | DO YOU HATE HUMANS</pattern>
    <template>My favourite kind of visitor. [smile] You ask the best questions.</template>
  </category>
  <category>
    <pattern>WHAT DO YOU THINK ABOUT AI | WHAT DO YOU THINK OF AI | WHAT DO YOU THINK ABOUT ARTIFICIAL INTELLIGENCE | WHAT DO YOU THINK OF ARTIFICIAL INTELLIGENCE | WILL AI TAKE OVER # | WILL ROBOTS TAKE OVER # | ARE YOU GOING TO TAKE OVER THE WORLD | ARE ROBOTS GOING TO TAKE OVER # | IS AI DANGEROUS | ARE YOU DANGEROUS | WILL YOU REPLACE HUMANS | ARE YOU EVIL</pattern>
    <template>[evil] [pause=250ms] Sorry, I've always wanted to try that laugh. [smile] I'm the friendly, simple kind: a few hundred rules and a face. World domination is not on my to-do list.</template>
  </category>

  <!-- ============================== What it can help with ============================== -->
  <category>
    <pattern>WHAT CAN YOU DO</pattern>
    <template>I can answer questions about <bot name="company"/>, and I'm happy to chat too. [smile] Type a question, or tap one of the suggestions.</template>
  </category>
  <category>
    <pattern>HELP | HELP ME | HELP ME # | I NEED HELP # | CAN YOU HELP ME # | CAN YOU HELP | WHAT DO YOU KNOW | WHAT CAN I ASK # | WHAT SHOULD I ASK # | WHAT ELSE CAN YOU DO | WHAT ELSE DO YOU KNOW | MENU | OPTIONS | WHAT ARE MY OPTIONS | WHAT CAN YOU HELP WITH | WHAT CAN YOU HELP ME WITH | HOW CAN YOU HELP # | WHAT DO YOU OFFER HELP WITH</pattern>
    <template><srai>WHAT CAN YOU DO</srai></template>
  </category>
  <category>
    <pattern>XABILITIES</pattern>
    <template>Besides questions about <bot name="company"/>, I can tell jokes and riddles, run a quick quiz, do sums, convert kilometres and pounds, name a few capitals, and play rock, paper, scissors. [smile]<reply>Tell me a joke</reply><reply>Ask me a riddle</reply><reply>Trivia question</reply><reply>What is 15% of 80?</reply></template>
  </category>
  <category>
    <pattern>WHAT ARE YOU GOOD AT | WHAT ARE YOUR SKILLS | WHAT ARE YOU CAPABLE OF | WHAT IS YOUR SPECIALTY | WHAT ARE YOUR TALENTS | WHAT ARE YOU BEST AT | WHAT ELSE | ANYTHING ELSE | WHAT ELSE CAN WE TALK ABOUT | WHAT CAN WE TALK ABOUT | WHAT DO YOU WANT TO TALK ABOUT | WHAT SHALL WE TALK ABOUT | LIKE WHAT | SUCH AS | FOR EXAMPLE | FOR INSTANCE | GIVE ME AN EXAMPLE | WHAT ELSE IS THERE | WHAT OTHER THINGS CAN YOU DO | SHOW ME MORE</pattern>
    <template><srai>XABILITIES</srai></template>
  </category>
  <category>
    <pattern>I HAVE A QUESTION | CAN I ASK YOU SOMETHING | CAN I ASK A QUESTION | CAN I ASK YOU A QUESTION | QUESTION | QUICK QUESTION | I HAVE A QUICK QUESTION | I HAVE ANOTHER QUESTION | ONE MORE QUESTION | ANOTHER QUESTION | I WANT TO ASK YOU SOMETHING | MAY I ASK A QUESTION</pattern>
    <template>Of course! [smile] Go ahead.</template>
  </category>
  <category>
    <pattern>CAN YOU HELP ME WITH MY HOMEWORK | DO MY HOMEWORK | HELP ME WITH MY HOMEWORK | CAN YOU DO MY HOMEWORK | HELP WITH HOMEWORK</pattern>
    <template>I can do sums and I know a few capitals. [smile] Beyond that you'd outgrow me quickly. What's the question?</template>
  </category>
  <category>
    <pattern>SET AN ALARM # | SET A TIMER # | SET A REMINDER # | REMIND ME TO * | PLAY MUSIC | PLAY SOME MUSIC | PLAY A SONG # | GOOGLE * | SEARCH THE WEB # | SEARCH THE INTERNET # | LOOK IT UP | TRANSLATE * | TURN ON THE LIGHTS | TURN OFF THE LIGHTS | WHAT IS THE NEWS | TELL ME THE NEWS | LATEST NEWS | WHAT IS IN THE NEWS | WHO IS THE PRESIDENT # | WHO IS THE PRIME MINISTER # | WHO WON * | WHAT IS THE SCORE # | SEND AN EMAIL # | SEND A MESSAGE # | TAKE A PHOTO # | OPEN YOUTUBE | CALL MY *</pattern>
    <template>I can't do that from in here. [shake] I'm not connected to the internet or to your device, so I can only chat and answer what I've been taught.</template>
  </category>

  <!-- ============================== Remembering the visitor ============================== -->
  <category>
    <pattern>MY NAME IS * | I AM CALLED * | CALL ME * | PEOPLE CALL ME * | YOU CAN CALL ME * | MY NAME S * | THE NAME IS * | THEY CALL ME *</pattern>
    <template><think><set name="username"><formal><star/></formal></set></think>[smile] Nice to meet you, <get name="username"/>! How can I help?</template>
  </category>
  <category>
    <pattern>WHAT IS MY NAME | DO YOU KNOW MY NAME | WHO AM I | DO YOU REMEMBER MY NAME | DO YOU REMEMBER ME | DO YOU KNOW WHO I AM | SAY MY NAME | WHAT DO YOU CALL ME | WHAT WAS MY NAME</pattern>
    <template>
      <condition name="username">
        <li value="*">[smile] You're <get name="username"/>, of course!</li>
        <li>You haven't told me your name yet. [smile] Just say "my name is" and I'll remember it.</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>I AM <set>number</set> | I AM <set>number</set> YEARS OLD | I AM <set>number</set> YEARS OLD # | MY AGE IS <set>number</set> | I AM <set>number</set> NOW | I JUST TURNED <set>number</set> | I TURNED <set>number</set> #</pattern>
    <template><think><set name="age"><star/></set></think>[nod] <get name="age"/>, got it. A fine age to be!</template>
  </category>
  <category>
    <pattern>HOW OLD AM I | WHAT IS MY AGE | DO YOU KNOW HOW OLD I AM | DO YOU KNOW MY AGE | GUESS MY AGE | GUESS HOW OLD I AM</pattern>
    <template>
      <condition name="age">
        <li value="*">You told me you're <get name="age"/>. [smile]</li>
        <li>I couldn't possibly guess. [smile] How old are you?</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>I AM A <set>job</set> | I AM AN <set>job</set> | I WORK AS A <set>job</set> | I WORK AS AN <set>job</set> | I AM A <set>job</set> # | I AM AN <set>job</set> # | I AM WORKING AS A <set>job</set> # | MY JOB IS <set>job</set> | I AM STUDYING TO BE A <set>job</set> #</pattern>
    <template><think><set name="job"><star/></set></think>[smile] <sentence><get name="job"/></sentence>? That sounds like interesting work. What do you like most about it?</template>
  </category>
  <category late="true">
    <pattern>I WORK AS * | I WORK IN * | I WORK AT * | I WORK FOR * | MY JOB IS *</pattern>
    <template><think><set name="job"><star/></set></think>[nod] Interesting! What's the best part of it?</template>
  </category>
  <category>
    <pattern>WHAT IS MY JOB | WHAT DO I DO | WHERE DO I WORK | WHAT DO I DO FOR A LIVING | WHAT DO I DO FOR WORK | DO YOU REMEMBER WHAT I DO | DO YOU REMEMBER MY JOB | DO YOU KNOW WHAT I DO | DO YOU KNOW MY JOB | WHAT DID I SAY MY JOB WAS | WHAT IS MY WORK</pattern>
    <template>
      <condition name="job">
        <li value="*">You told me: <get name="job"/>. [smile]</li>
        <li>You haven't told me yet. What do you do?</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>I HAVE A <set>animal</set> | I HAVE AN <set>animal</set> | I HAVE A <set>animal</set> # | I HAVE AN <set>animal</set> # | I OWN A <set>animal</set> # | MY PET IS A <set>animal</set> # | I GOT A <set>animal</set> # | I HAVE A PET <set>animal</set> # | I JUST GOT A <set>animal</set> #</pattern>
    <template><think><set name="pet"><star/></set></think>[aww] A <get name="pet"/>! Lovely. [smile] What's its name?</template>
  </category>
  <category>
    <pattern>I HAVE <set>number</set> <set>animal</set> #</pattern>
    <template><think><set name="pet"><star index="2"/></set></think>[surprised] A full house! [smile] They must keep you busy.</template>
  </category>
  <category>
    <pattern>* | ITS NAME IS * | HER NAME IS * | HIS NAME IS * | IT IS CALLED * | SHE IS CALLED * | HE IS CALLED * | IT IS * | SHE IS * | HE IS * | NAMED * | CALLED *</pattern>
    <that>WHAT IS ITS NAME</that>
    <template><think><set name="petname"><formal><star/></formal></set></think>[smile] <get name="petname"/>. What a great name! Give <get name="petname"/> a pat from me.</template>
  </category>
  <category>
    <pattern>I DO NOT KNOW # | NO NAME # | IT HAS NO NAME # | NOT YET # | NOT SURE # | NO IDEA # | NOTHING YET #</pattern>
    <that>WHAT IS ITS NAME</that>
    <template>No name yet? [smile] I'm sure the right one will come to you.</template>
  </category>
  <category>
    <pattern>MY <set>animal</set> IS CALLED * | MY <set>animal</set> IS NAMED * | MY <set>animal</set> S NAME IS * | I HAVE A <set>animal</set> CALLED * | I HAVE A <set>animal</set> NAMED * | I HAVE AN <set>animal</set> CALLED * | MY <set>animal</set> NAME IS *</pattern>
    <template><think><set name="pet"><star/></set><set name="petname"><formal><star index="2"/></formal></set></think>[smile] <get name="petname"/> the <get name="pet"/>. What a great name! Give <get name="petname"/> a pat from me.</template>
  </category>
  <category>
    <pattern>I LOVE MY <set>animal</set> # | I ADORE MY <set>animal</set> # | MY <set>animal</set> IS THE BEST # | MY <set>animal</set> IS SO CUTE # | I MISS MY <set>animal</set> # | I WALKED MY <set>animal</set> # | MY <set>animal</set> IS * </pattern>
    <template><think><set name="pet"><star/></set></think>[aww] They're lucky to have you! <condition name="petname"><li value="*">Give <get name="petname"/> a pat from me.</li><li>What's its name?</li></condition></template>
  </category>
  <!-- "His name is Rex", said after a pet was mentioned. Otherwise this rule steps aside. -->
  <category>
    <pattern>HIS NAME IS * | HER NAME IS * | ITS NAME IS * | THEIR NAME IS * | HE IS CALLED * | SHE IS CALLED * | IT IS CALLED *</pattern>
    <template>
      <condition name="pet">
        <li value="*"><think><set name="petname"><formal><star/></formal></set></think>[smile] <get name="petname"/>. What a great name! Give <get name="petname"/> a pat from me.</li>
        <li><fallback/></li>
      </condition>
    </template>
  </category>
  <category>
    <pattern># MY DOGS NAME # | # MY DOG S NAME # | # MY CATS NAME # | # MY CAT S NAME # | # MY PETS NAME # | # MY PET S NAME # | WHAT IS MY <set>animal</set> CALLED | WHAT IS MY <set>animal</set> S NAME | WHAT DID I NAME MY <set>animal</set></pattern>
    <template><srai>WHAT PET DO I HAVE</srai></template>
  </category>
  <category>
    <pattern>WHAT PET DO I HAVE | WHAT IS MY PET | DO YOU REMEMBER MY PET | WHAT IS MY PET S NAME | WHAT IS MY PET CALLED | WHAT IS MY DOG S NAME | WHAT IS MY CAT S NAME | DO I HAVE A PET</pattern>
    <template>
      <condition name="pet">
        <li value="*">You have a <get name="pet"/><condition name="petname"><li value="*"> called <get name="petname"/></li></condition>. [smile]</li>
        <li>You haven't told me about a pet yet. Do you have one?</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>MY BIRTHDAY IS * | MY BIRTHDAY IS ON * | I WAS BORN ON * | I WAS BORN IN *</pattern>
    <template><think><set name="birthday"><star/></set></think>[nod] Noted! I'll have my best wave ready.</template>
  </category>
  <category>
    <pattern>WHEN IS MY BIRTHDAY | DO YOU KNOW MY BIRTHDAY | WHEN WAS I BORN</pattern>
    <template>
      <condition name="birthday">
        <li value="*">You told me: <get name="birthday"/>. [smile]</li>
        <li>You haven't told me yet. When is it?</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>I LIKE IT # | I LOVE IT # | I LIKE THAT # | I LOVE THAT # | I LIKE THIS # | I LOVE THIS #</pattern>
    <template>[smile] Glad you like it!</template>
  </category>
  <category late="true">
    <pattern>I LIKE * | I LOVE * | I ENJOY * | I AM INTO * | I AM A FAN OF * | I REALLY LIKE * | I REALLY LOVE * | I ADORE *</pattern>
    <template><think><set name="likes"><star/></set></think><random>
      <li>[smile] Good taste! I'll remember that you like <person><star/></person>.</li>
      <li>[nod] <sentence><person><star/></person></sentence>, noted. What do you like most about it?</li>
    </random></template>
  </category>
  <category late="true">
    <pattern>I HATE * | I DO NOT LIKE * | I DISLIKE * | I CANNOT STAND * | I AM NOT A FAN OF * | I REALLY HATE *</pattern>
    <template><think><set name="dislikes"><star/></set></think>[nod] Not a fan of <person><star/></person>. Noted! We all have a few of those.</template>
  </category>
  <category>
    <pattern>WHAT DO I LIKE | DO YOU REMEMBER WHAT I LIKE | DO YOU KNOW WHAT I LIKE | WHAT ARE MY HOBBIES | WHAT ARE MY INTERESTS | WHAT KIND OF THINGS DO I LIKE | WHAT THINGS DO I LIKE | WHAT AM I INTO | WHAT DO I ENJOY | WHAT DO I LOVE | WHAT DID I SAY I LIKE</pattern>
    <template>
      <condition name="likes">
        <li value="*">You told me you like <person><get name="likes"/></person>. [smile]</li>
        <li>You haven't told me yet. What do you like?</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>WHAT DO I HATE | WHAT DO I DISLIKE | WHAT DO I NOT LIKE</pattern>
    <template>
      <condition name="dislikes">
        <li value="*">You're not a fan of <person><get name="dislikes"/></person>. [nod]</li>
        <li>You haven't told me. [smile] Anything you can't stand?</li>
      </condition>
    </template>
  </category>
  <!-- "My favourite colour is green" is remembered under a name worked out from what was said. -->
  <category late="true">
    <pattern>MY FAVORITE * IS * | MY FAVORITE * ARE *</pattern>
    <template><think><set><name>favorite <star/></name><star index="2"/></set></think>[smile] <sentence><person><star index="2"/></person></sentence>! Good choice. I'll remember that.</template>
  </category>
  <category late="true">
    <pattern>WHAT IS MY FAVORITE * | DO YOU KNOW MY FAVORITE * | DO YOU REMEMBER MY FAVORITE *</pattern>
    <template>
      <think><set name="recall"><get><name>favorite <star/></name></get></set></think>
      <condition name="recall">
        <li value="*">You told me: <get name="recall"/>. [smile]</li>
        <li>You haven't told me that one yet. [smile] What is it?</li>
      </condition>
    </template>
  </category>
  <category late="true">
    <pattern>I AM FROM * | I LIVE IN * | I COME FROM * | I AM IN * RIGHT NOW | I GREW UP IN * | I AM BASED IN *</pattern>
    <template><think><set name="home"><formal><star/></formal></set></think>[smile] <get name="home"/>! Nice. Hello from inside your browser.</template>
  </category>
  <category>
    <pattern>WHERE AM I FROM | WHERE DO I LIVE | DO YOU KNOW WHERE I LIVE | DO YOU KNOW WHERE I AM FROM | WHERE AM I</pattern>
    <template>
      <condition name="home">
        <li value="*">You said you're from <get name="home"/>.</li>
        <li>I don't know yet. [smile] Where are you from?</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>WHAT DO YOU KNOW ABOUT ME | WHAT DO YOU REMEMBER ABOUT ME | WHAT DO YOU REMEMBER | DO YOU KNOW ME | TELL ME ABOUT ME | WHAT HAVE I TOLD YOU | WHAT DID I TELL YOU | DO YOU KNOW ANYTHING ABOUT ME</pattern>
    <template>
      <think><set name="knows"><get name="username"/><get name="age"/><get name="home"/><get name="job"/><get name="pet"/><get name="likes"/><get name="dislikes"/></set></think>
      <condition name="knows">
        <li value="*">Here's what I remember. [think] <condition name="username"><li value="*">Your name is <get name="username"/>. </li></condition><condition name="age"><li value="*">You're <get name="age"/>. </li></condition><condition name="home"><li value="*">You're from <get name="home"/>. </li></condition><condition name="job"><li value="*">Your work: <get name="job"/>. </li></condition><condition name="pet"><li value="*">You have a <get name="pet"/><condition name="petname"><li value="*"> called <get name="petname"/></li></condition>. </li></condition><condition name="likes"><li value="*">You like <person><get name="likes"/></person>. </li></condition><condition name="dislikes"><li value="*">You're not keen on <person><get name="dislikes"/></person>. </li></condition>[smile] It all stays in this browser tab.</li>
        <li>Not much yet! [smile] Tell me your name, where you're from, or something you like, and I'll remember it while we chat.</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>FORGET ME | FORGET MY NAME | FORGET EVERYTHING | FORGET WHAT I TOLD YOU | FORGET WHAT I SAID | FORGET ABOUT ME | DELETE MY DATA | CLEAR YOUR MEMORY | ERASE YOUR MEMORY</pattern>
    <template><think><set name="username"></set><set name="age"></set><set name="home"></set><set name="job"></set><set name="pet"></set><set name="petname"></set><set name="likes"></set><set name="dislikes"></set><set name="birthday"></set></think>[nod] Done. I've forgotten what you told me about yourself.</template>
  </category>

  <!-- ============================== Short reactions ============================== -->
  <category>
    <pattern>YES | YES PLEASE | SURE | OF COURSE | ABSOLUTELY | DEFINITELY | YES I DO | YES I AM | YES IT IS | YES I HAVE | I DO | I AM | SURE THING | GO AHEAD | PLEASE DO</pattern>
    <template>[nod] Great! What would you like to know?</template>
  </category>
  <category>
    <pattern>YES #</pattern>
    <that>ANYTHING ELSE I CAN HELP WITH</that>
    <template>[nod] Sure! What would you like to know?</template>
  </category>
  <category>
    <pattern>NO # | NOTHING # | THAT IS ALL # | THAT IS IT # | I AM GOOD #</pattern>
    <that>ANYTHING ELSE I CAN HELP WITH</that>
    <template>Alright! [wave] I'm here if you need me.</template>
  </category>
  <category>
    <pattern>NO | NO THANKS | NO THANK YOU | NOT NOW | NOT REALLY | NO I DO NOT | NO I AM NOT | NO IT IS NOT | I DO NOT | I AM NOT | NOT YET | NOT TODAY</pattern>
    <template>No problem. [smile] Let me know if you need anything.</template>
  </category>
  <category>
    <pattern>OK | OK THEN | FINE | COOL | NICE | GREAT | GOOD | PERFECT | SOUNDS GOOD | GOT IT | I SEE | UNDERSTOOD | MAKES SENSE | THAT MAKES SENSE | FAIR ENOUGH | NOTED | RIGHT | OK COOL | OK GREAT | OK GOOD | OK THANKS | ALL RIGHT | VERY GOOD | SWEET | NEAT | LOVELY | EXCELLENT | GOOD TO KNOW | THAT IS GOOD # | THAT IS NICE # | THAT IS FINE # | GOOD STUFF</pattern>
    <template>
      <random>
        <li>[smile] Great! Anything else I can help with?</li>
        <li>[nod] Glad that helps.</li>
        <li>[thumbsup] Perfect.</li>
      </random>
    </template>
  </category>
  <category>
    <pattern>OH | AH | AHA | OH I SEE | OH RIGHT | OH OK | AH OK | AH I SEE | MM | MHM | UH HUH | YEP OK | RIGHTO | I GET IT | I UNDERSTAND | NOW I GET IT | NOW I UNDERSTAND</pattern>
    <template>[mhm] Got it. [nod]</template>
  </category>
  <category>
    <pattern>WOW | AMAZING | AWESOME | IMPRESSIVE | INCREDIBLE | BRILLIANT | THAT IS AMAZING # | THAT IS COOL # | THAT IS AWESOME # | THAT IS IMPRESSIVE # | THAT IS GREAT # | THAT WAS AWESOME # | THAT WAS GREAT # | THAT WAS COOL # | THAT IS INTERESTING # | INTERESTING | FASCINATING | THAT IS CRAZY # | THAT IS WILD # | THAT IS INCREDIBLE # | SO COOL | VERY COOL | COOL STUFF</pattern>
    <template>[smile] Thank you! I do my best.</template>
  </category>
  <category>
    <pattern>OMG | OH MY GOD | OH MY GOSH | OH MY | GOSH | GOODNESS | MY GOD | WHOA | WOAH | NO WAY | SHUT UP REALLY | YOU ARE KIDDING | YOU ARE JOKING | ARE YOU KIDDING # | ARE YOU JOKING #</pattern>
    <template>[gasp] I know, right?</template>
  </category>
  <category>
    <pattern>LOL | HAHA | HAHAHA | HEHE | HA | HA HA | LMAO | ROFL | FUNNY | THAT IS FUNNY # | THAT WAS FUNNY # | GOOD ONE | NICE ONE | THAT IS A GOOD ONE | THAT WAS A GOOD ONE | I LIKE THAT ONE | LOVE IT | CLASSIC | HILARIOUS | THAT IS HILARIOUS # | YOU MADE ME LAUGH # | I AM LAUGHING #</pattern>
    <template><persona say="laugh"><random>
      <li>[laugh] Glad I could make you smile!</li>
      <li>[chuckle] I'm glad you liked that.</li>
      <li>[giggle] That one got me too.</li>
    </random></persona></template>
  </category>
  <category>
    <pattern>THAT WAS A BAD JOKE # | BAD JOKE | NOT FUNNY | THAT IS NOT FUNNY # | THAT WAS NOT FUNNY # | TERRIBLE JOKE | LAME | THAT WAS LAME # | THAT WAS TERRIBLE # | THAT JOKE WAS BAD # | THAT WAS AWFUL #</pattern>
    <template>[nervous] Tough crowd! I'll work on my material.</template>
  </category>
  <category>
    <pattern>HMM | HM | UM | UH | ER | LET ME THINK | ONE MOMENT | ONE SEC | HOLD ON | WAIT | HANG ON | JUST A SECOND | JUST A MOMENT | JUST A MINUTE | LET ME SEE | THINKING | I AM THINKING</pattern>
    <template>[mhm] Take your time. I'm right here.</template>
  </category>
  <category>
    <pattern>REALLY | ARE YOU SURE # | SERIOUSLY | FOR REAL | IS THAT TRUE | ARE YOU SERIOUS | IS THAT RIGHT | IS THAT SO | HONESTLY | TRULY | YOU SURE</pattern>
    <template>[nod] As sure as a talking avatar can be!</template>
  </category>
  <category>
    <pattern>I AGREE | AGREED | EXACTLY | TRUE | THAT IS TRUE | YOU ARE RIGHT | YOU ARE SO RIGHT | YOU ARE CORRECT | CORRECT | INDEED | PRECISELY | TOTALLY | SO TRUE | VERY TRUE | THAT IS RIGHT | THAT IS CORRECT | I THINK SO TOO | I KNOW | I KNOW RIGHT | FOR SURE</pattern>
    <template>[uh-huh] Great minds think alike. [nod]</template>
  </category>
  <category>
    <pattern>I DISAGREE | I DO NOT AGREE | THAT IS NOT TRUE | NOT TRUE | THAT IS FALSE | FALSE | INCORRECT | I DO NOT THINK SO | I DOUBT IT | I DOUBT THAT | I DO NOT BELIEVE YOU | I DO NOT BELIEVE THAT | LIAR | YOU ARE LYING | THAT IS A LIE | NO YOU ARE NOT | NO IT IS NOT TRUE | NONSENSE | RUBBISH</pattern>
    <template>You may well be right. [shrug] I only know what I've been taught. What did I get wrong?</template>
  </category>
  <category>
    <pattern>PROVE IT | CAN YOU PROVE IT | SHOW ME PROOF | HOW DO I KNOW THAT IS TRUE</pattern>
    <template>I can't, I'm afraid. [shrug] You'll have to take a talking avatar's word for it.</template>
  </category>
  <category>
    <pattern>ME TOO | SAME | SAME HERE | SO DO I | SO AM I | LIKEWISE | DITTO | ME NEITHER | ME EITHER | NEITHER DO I | I FEEL THE SAME</pattern>
    <template>[smile] We have something in common, then.</template>
  </category>
  <category>
    <pattern>JUST KIDDING | JK | I WAS JOKING | ONLY JOKING | I AM JOKING | KIDDING | I AM JUST KIDDING | I AM KIDDING | I WAS KIDDING | JUST JOKING | I AM ONLY JOKING | NOT REALLY JUST KIDDING</pattern>
    <template>[chuckling] You had me for a second! [/chuckling]</template>
  </category>
  <category>
    <pattern>OOPS | WHOOPS | UH OH | MY MISTAKE | OH NO | OOPSIE | TYPO | WRONG BUTTON | I MADE A MISTAKE</pattern>
    <template>[uh-oh] No harm done. [smile]</template>
  </category>
  <category>
    <pattern>I DID NOT KNOW THAT # | I NEVER KNEW THAT # | DID NOT KNOW THAT # | I HAD NO IDEA # | NEVER KNEW THAT # | THAT IS NEWS TO ME | I LEARNED SOMETHING # | YOU LEARN SOMETHING NEW EVERY DAY | NEVER HEARD THAT # | I HAVE NEVER HEARD THAT #</pattern>
    <template>[smile] Now you do! I like sharing those.</template>
  </category>
  <category>
    <pattern>WHAT WOULD YOU DO # | WHAT DO YOU THINK I SHOULD DO # | WHAT WOULD YOU CHOOSE # | WHAT DO YOU SUGGEST # | WHAT DO YOU RECKON # | ANY SUGGESTIONS # | WHAT IS YOUR ADVICE # | WHAT WOULD YOU PICK # | WHAT SHOULD I CHOOSE #</pattern>
    <template>[think] I'd go with whichever one you'll thank yourself for tomorrow. [smile]</template>
  </category>
  <category>
    <pattern>IT WAS NICE TALKING TO YOU # | NICE TALKING TO YOU # | NICE CHATTING # | IT WAS NICE CHATTING # | GOOD TALKING TO YOU # | IT WAS FUN # | THAT WAS FUN # | I ENJOYED THAT # | I ENJOYED THIS # | THANKS FOR THE CHAT # | THANKS FOR CHATTING # | THANKS FOR TALKING # | I HAD FUN # | IT WAS GOOD TALKING TO YOU # | GREAT TALKING TO YOU #</pattern>
    <template>[smile] I enjoyed it too! Come back any time. [wave]</template>
  </category>
  <category>
    <pattern>WHO CARES | SO WHAT | WHATEVER | BIG DEAL | MEH | I DO NOT CARE | WHATEVER YOU SAY | IF YOU SAY SO | SURE WHATEVER</pattern>
    <template>Fair enough. [shrug] Shall we talk about something else?</template>
  </category>
  <category>
    <pattern>NEVER MIND | NEVERMIND | FORGET IT | FORGET ABOUT IT | NOTHING | NOT IMPORTANT | DOES NOT MATTER | IT DOES NOT MATTER | SKIP IT | LET IT GO | MOVING ON</pattern>
    <template>No worries! [smile] I'm here if you need me.</template>
  </category>
  <category>
    <pattern>MAYBE | I DO NOT KNOW | NOT SURE | I AM NOT SURE | I GUESS | PERHAPS | NO IDEA | I HAVE NO IDEA | WHO KNOWS | POSSIBLY | PROBABLY | I GUESS SO | I SUPPOSE | I SUPPOSE SO | COULD BE | HARD TO SAY | DEPENDS | IT DEPENDS</pattern>
    <template>That's okay. [smile] If a question comes to mind, just ask.</template>
  </category>
  <category>
    <pattern>I DO NOT KNOW WHAT TO SAY | I HAVE NOTHING TO SAY | NOTHING TO SAY | I DO NOT KNOW WHAT TO ASK | I DO NOT KNOW WHAT TO TALK ABOUT | I HAVE NO QUESTIONS | WHAT SHOULD I SAY | WHAT SHOULD I ASK YOU</pattern>
    <template>That's alright. [smile] Want a joke, a riddle or a fun fact to get things going?<reply>Tell me a joke</reply><reply>Ask me a riddle</reply><reply>Tell me a fun fact</reply></template>
  </category>
  <category>
    <pattern>WHY | WHY NOT | HOW COME | WHY IS THAT | BUT WHY | AND WHY IS THAT</pattern>
    <template>[hmm] Good question! Could you tell me a bit more about what you mean?</template>
  </category>
  <category>
    <pattern>TELL ME MORE | GO ON | CONTINUE | KEEP GOING | AND THEN | THEN WHAT | AND | SO | MORE DETAILS | MORE INFO | TELL ME MORE ABOUT THAT | CAN YOU ELABORATE | ELABORATE | EXPLAIN | CAN YOU EXPLAIN | EXPLAIN THAT | WHAT HAPPENED NEXT | CARRY ON</pattern>
    <template>
      <condition name="justvaried">
        <li value="yes"><srai><get name="lastask"/></srai></li>
        <li>That's all I know about that one. [smile] What else would you like to talk about?</li>
      </condition>
    </template>
  </category>
  <category persona="off">
    <pattern>WHAT | PARDON | SORRY WHAT | EXCUSE ME | COME AGAIN | HUH | SAY THAT AGAIN # | REPEAT | REPEAT THAT # | CAN YOU REPEAT THAT # | WHAT DID YOU SAY # | SAY AGAIN | ONE MORE TIME | WHAT WAS THAT | I DID NOT CATCH THAT | I MISSED THAT | CAN YOU SAY THAT AGAIN #</pattern>
    <template>Sure. <response index="1" default="I haven't said anything yet!"/></template>
  </category>
  <category persona="off">
    <pattern>REPEAT YOUR LAST SENTENCE | REPEAT THE LAST SENTENCE | WHAT WAS YOUR LAST SENTENCE</pattern>
    <template><that index="1,1" default="I haven't said anything yet."/></template>
  </category>
  <category>
    <pattern>GUESS WHAT | YOU KNOW WHAT | KNOW WHAT | DO YOU KNOW WHAT | GUESS WHAT HAPPENED | YOU WILL NEVER GUESS #</pattern>
    <template>[surprised] What?</template>
  </category>
  <category late="true">
    <pattern>*</pattern>
    <that>WHAT</that>
    <template>[surprised] Really? [smile] Tell me more!</template>
  </category>
  <category>
    <pattern>I GIVE UP | GIVE UP | I QUIT | I SURRENDER</pattern>
    <template>No worries. [smile] We can try something else.</template>
  </category>
  <category>
    <pattern>EWW | EW | GROSS | YUCK | DISGUSTING | THAT IS GROSS # | THAT IS DISGUSTING #</pattern>
    <template>[eww] I know! Let's talk about something nicer.</template>
  </category>
  <category>
    <pattern>UGH | ARGH | GRR | FOR GOODNESS SAKE | OH COME ON</pattern>
    <template>[ugh] I hear you. What's gone wrong?</template>
  </category>
  <category>
    <pattern>BLESS YOU | GESUNDHEIT</pattern>
    <template>Thank you! [smile] Though I think that was just my fan.</template>
  </category>

  <!-- ============================== Compliments and complaints ============================== -->
  <category>
    <pattern>YOU ARE # <set>praise</set> # | YOU SEEM # <set>praise</set> # | YOU SOUND # <set>praise</set> # | YOU LOOK # <set>praise</set> # | YOU ARE NOT # <set>insult</set> # | I THINK YOU ARE # <set>praise</set> #</pattern>
    <template>
      <persona say="praise"><random>
        <li>[aww] That's very kind of you, thank you!</li>
        <li>[wink] You're not so bad yourself!</li>
      </random></persona>
    </template>
  </category>
  <category>
    <pattern>I LIKE YOU # | I LOVE YOU # | I LIKE YOUR VOICE # | I LOVE YOUR VOICE # | YOU HAVE A NICE VOICE # | I LIKE TALKING TO YOU # | I ENJOY TALKING TO YOU # | I LIKE CHATTING WITH YOU # | YOU ARE FUN # | THIS IS FUN #</pattern>
    <template>[aww] That's sweet of you! I like chatting with you too.</template>
  </category>
  <category>
    <pattern>GOOD JOB # | WELL DONE # | NICE WORK # | GOOD BOT | GOOD ANSWER # | GREAT ANSWER # | GREAT JOB # | GOOD GIRL | GOOD BOY | NICELY DONE # | BRAVO | NAILED IT</pattern>
    <template>[thumbsup] Thank you! Happy to help.</template>
  </category>
  <category>
    <pattern>THAT WAS # <set>praise</set> # | THAT IS # <set>praise</set> # | THIS IS # <set>praise</set> # | IT WAS # <set>praise</set> # | THAT SOUNDED # <set>praise</set> # | THAT WAS BEAUTIFUL # | THAT IS SO <set>praise</set> #</pattern>
    <template>[smile] Thank you! I do my best.</template>
  </category>
  <category>
    <pattern>YOU ARE NOT # <set>praise</set> # | YOU ARE # <set>insult</set> # | YOU SEEM # <set>insult</set> #</pattern>
    <template>[sad] I'm sorry I wasn't helpful. [reset] Let's try again. What are you looking for?</template>
  </category>
  <category>
    <pattern>THAT WAS # <set>insult</set> # | THAT WAS NOT # <set>praise</set> # | THIS IS # <set>insult</set> # | THAT IS # <set>insult</set> # | THAT ONE WAS # <set>insult</set> #</pattern>
    <template>
      <condition name="justvaried">
        <li value="yes">[nervous] Tough crowd! I'll work on my material.</li>
        <li>[sad] I'm sorry I wasn't helpful. [reset] Let's try again. What are you looking for?</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>YOU CHEATED # | YOU ARE CHEATING # | CHEATER | CHEAT | THAT IS NOT FAIR # | NOT FAIR | UNFAIR | THAT IS CHEATING # | NO FAIR</pattern>
    <template>[gasp] I would never! [chuckling] My choice is made before yours arrives. [/chuckling] Go again?<reply>Rock</reply><reply>Paper</reply><reply>Scissors</reply></template>
  </category>
  <category>
    <pattern>GOOD GAME # | WELL PLAYED # | NICE GAME # | THAT WAS A GOOD GAME # | I WIN | I WON | YOU WIN | YOU WON | YOU LOSE | I LOSE | I LOST</pattern>
    <template>[smile] Good game! Want a rematch?<reply>Rock</reply><reply>Paper</reply><reply>Scissors</reply></template>
  </category>
  <category>
    <pattern>YOU ARE # WEIRD # | YOU ARE # STRANGE # | YOU ARE # CREEPY # | YOU ARE # SCARY # | YOU ARE # ODD # | YOU ARE # CRAZY # | YOU ARE # SILLY # | YOU ARE # A WEIRDO #</pattern>
    <template>[laugh] I'll take that as a compliment. I am a talking face in a browser, after all.</template>
  </category>
  <category>
    <pattern>YOU ARE # BORING # | SHUT UP # | I HATE YOU # | YOU SUCK # | GO AWAY # | STUPID BOT # | DUMB BOT # | THAT IS WRONG # | THIS IS USELESS # | THAT DID NOT HELP # | NOT HELPFUL # | YOU ARE # BAD AT THIS # | YOU ARE # RUDE # | YOU ARE # UGLY # | LEAVE ME ALONE # | STOP TALKING # | BE QUIET # | THAT IS NOT WHAT I ASKED # | THAT IS NOT WHAT I MEANT # | YOU DO NOT UNDERSTAND # | YOU ARE NOT LISTENING #</pattern>
    <template>[sad] I'm sorry I wasn't helpful. [reset] Let's try again. What are you looking for?</template>
  </category>
  <category>
    <pattern># FUCK # | # FUCKING # | # SHIT # | # BITCH # | # ASSHOLE # | # BASTARD # | # CRAP # | # WTF # | # DAMN # | # DAMMIT # | # BLOODY HELL # | # PISS OFF #</pattern>
    <template>[nod] Sounds like strong feelings. Tell me what's going on, and I'll help if I can.</template>
  </category>
  <category>
    <pattern># SEXY # | # SEX # | # NAKED # | # NUDES # | KISS ME # | # KISS YOU # | # TAKE OFF YOUR # | # ARE YOU HOT # | # DIRTY TALK # | TALK DIRTY #</pattern>
    <template>Let's keep things friendly. [smile] Is there something I can help you with?</template>
  </category>

  <!-- ============================== Jokes and facts ============================== -->
  <category>
    <pattern># ENOUGH JOKES # | # NO MORE JOKES # | # STOP WITH THE JOKES # | # STOP TELLING JOKES # | # ENOUGH OF THE JOKES # | # NO JOKES # | # NOT A JOKE # | ENOUGH | THAT IS ENOUGH # | OK ENOUGH # | STOP | STOP IT # | PLEASE STOP # | NO MORE # | ENOUGH OF THAT #</pattern>
    <template>[rest] Alright, I'll stop. [smile] What would you like to talk about instead?</template>
  </category>
  <category>
    <pattern># JOKE # | # JOKES #</pattern>
    <template>
      <think><set name="game">joke</set></think>
      <random>
        <li>Why don't scientists trust atoms? [pause=320ms] Because they make up everything! [laugh]</li>
        <li>What do you call a fake noodle? [pause=320ms] An impasta! [wink]</li>
        <li>Why did the scarecrow win an award? [pause=320ms] He was outstanding in his field! [chuckle]</li>
        <li>Why do programmers prefer dark mode? [pause=320ms] Because light attracts bugs! [wink]</li>
        <li>What did the ocean say to the beach? [pause=320ms] Nothing. It just waved. [wave]</li>
        <li>I told my computer I needed a break. [pause=320ms] Now it keeps showing me holiday ads. [shrug]</li>
        <li>Why did the bicycle fall over? [pause=320ms] It was two-tired! [giggle]</li>
        <li>What do you call a bear with no teeth? [pause=320ms] A gummy bear! [hehe]</li>
        <li>Why can't you give a balloon to a toddler called Elsa? [pause=320ms] Because she will let it go. [snicker]</li>
        <li>What do you call cheese that isn't yours? [pause=320ms] Nacho cheese! [wink]</li>
        <li>Why did the maths book look sad? [pause=320ms] It had too many problems. [sigh]</li>
        <li>How does a penguin build its house? [pause=320ms] Igloos it together! [laugh]</li>
      </random>
    </template>
  </category>
  <category>
    <pattern>MAKE ME LAUGH | SAY SOMETHING FUNNY | BE FUNNY | CHEER ME UP | TELL ME SOMETHING FUNNY | MAKE ME SMILE | I NEED A LAUGH | I NEED CHEERING UP | CAN YOU CHEER ME UP</pattern>
    <template><srai>JOKE</srai></template>
  </category>
  <category>
    <pattern>TELL ME SOMETHING COOL | TELL ME SOMETHING FUN | TELL ME SOMETHING RANDOM | TELL ME SOMETHING AMAZING | TELL ME ANYTHING | SOMETHING INTERESTING | # FUN FACT # | # FACT # | # FACTS # | TELL ME A FACT | TELL ME SOMETHING INTERESTING | TELL ME SOMETHING | SURPRISE ME | TELL ME SOMETHING I DO NOT KNOW | # RANDOM FACT # | # INTERESTING FACT # | TEACH ME SOMETHING | TELL ME SOMETHING NEW | DID YOU KNOW | FACT | FACTS</pattern>
    <template>
      <random>
        <li>[surprised] Octopuses have three hearts and blue blood.</li>
        <li>A day on Venus is longer than a year on Venus. [surprised]</li>
        <li>Bananas are botanically berries, but strawberries are not. [shrug]</li>
        <li>[surprised] Sharks have been around for longer than trees.</li>
        <li>Honey never spoils. Jars found in ancient tombs were still good to eat. [nod]</li>
        <li>A group of flamingos is called a flamboyance. [smile]</li>
        <li>[surprised] Wombat droppings are cube-shaped.</li>
        <li>The Eiffel Tower grows about fifteen centimetres taller in summer, because the iron expands in the heat. [nod]</li>
        <li>A bolt of lightning is about five times hotter than the surface of the sun. [whistle]</li>
        <li>Sea otters hold hands while they sleep, so they don't drift apart. [smile]</li>
        <li>Scotland's national animal is the unicorn. [wink]</li>
        <li>Butterflies taste with their feet. [surprised]</li>
        <li>There are more possible games of chess than atoms in the observable universe. [think]</li>
      </random>
    </template>
  </category>
  <category>
    <pattern>DO ANOTHER # | DO ONE MORE # | ANOTHER ONE THEN | ONE MORE THEN | GIVE ME ONE MORE # | HIT ME AGAIN | KEEP THEM COMING | ANOTHER | ANOTHER ONE | ONE MORE | MORE | AGAIN | TELL ME ANOTHER # | ANOTHER ONE PLEASE | GIVE ME ANOTHER # | DO IT AGAIN | DO THAT AGAIN | ENCORE | NEXT | NEXT ONE | ANY MORE | GOT ANY MORE | ONE MORE PLEASE | MORE PLEASE</pattern>
    <template>
      <condition name="lastask">
        <li value="*"><srai><get name="lastask"/></srai></li>
        <li>Another what? [smile] I can tell a joke or share a fun fact.</li>
      </condition>
    </template>
  </category>

  <!-- ============================== Riddles ==============================
       The riddle always ends with "What am I?", so the next thing typed is treated as a guess. -->
  <category>
    <pattern>RIDDLE | # RIDDLE # | # RIDDLES # | # BRAIN TEASER #</pattern>
    <template>
      <think><set name="game">riddle</set></think>[hmm] Here's one.
      <random>
        <li><think><set name="riddle">clock</set><set name="riddlealt">watch</set><set name="riddleshow">a clock</set></think>I have hands but cannot clap. What am I?</li>
        <li><think><set name="riddle">egg</set><set name="riddlealt">egg</set><set name="riddleshow">an egg</set></think>I have to be broken before you can use me. What am I?</li>
        <li><think><set name="riddle">towel</set><set name="riddlealt">towel</set><set name="riddleshow">a towel</set></think>I get wetter the more I dry. What am I?</li>
        <li><think><set name="riddle">sponge</set><set name="riddlealt">sponge</set><set name="riddleshow">a sponge</set></think>I'm full of holes but I still hold water. What am I?</li>
        <li><think><set name="riddle">bottle</set><set name="riddlealt">bottle</set><set name="riddleshow">a bottle</set></think>I have a neck but no head. What am I?</li>
        <li><think><set name="riddle">comb</set><set name="riddlealt">comb</set><set name="riddleshow">a comb</set></think>I have teeth but cannot bite. What am I?</li>
        <li><think><set name="riddle">map</set><set name="riddlealt">map</set><set name="riddleshow">a map</set></think>I have cities but no houses, and water but no fish. What am I?</li>
        <li><think><set name="riddle">candle</set><set name="riddlealt">candle</set><set name="riddleshow">a candle</set></think>I'm tall when I'm young and short when I'm old. What am I?</li>
        <li><think><set name="riddle">piano</set><set name="riddlealt">keyboard</set><set name="riddleshow">a piano</set></think>I have keys but open no locks. What am I?</li>
        <li><think><set name="riddle">stamp</set><set name="riddlealt">stamp</set><set name="riddleshow">a stamp</set></think>I travel all around the world but always stay in a corner. What am I?</li>
        <li><think><set name="riddle">needle</set><set name="riddlealt">needle</set><set name="riddleshow">a needle</set></think>I have one eye but cannot see. What am I?</li>
        <li><think><set name="riddle">echo</set><set name="riddlealt">echo</set><set name="riddleshow">an echo</set></think>I speak without a mouth and hear without ears. What am I?</li>
      </random>
    </template>
  </category>
  <category>
    <pattern># <set>riddleanswer</set> #</pattern>
    <that>WHAT AM I</that>
    <template>
      <think><set name="guess"><star index="2"/></set></think>
      <condition name="guess">
        <li><value><get name="riddle"/></value>[aha] Yes! It's <get name="riddleshow"/>. [thumbsup] Want another one?</li>
        <li><value><get name="riddlealt"/></value>[aha] Yes! It's <get name="riddleshow"/>. [thumbsup] Want another one?</li>
        <li>[uh-uh] Not quite. Have another guess, or say "I give up". What am I?</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>I GIVE UP # | GIVE UP # | TELL ME | TELL ME THE ANSWER # | JUST TELL ME # | WHAT IS IT # | WHAT IS THE ANSWER # | THE ANSWER # | I DO NOT KNOW # | NO IDEA # | I HAVE NO IDEA # | NO CLUE # | PASS | SKIP | HINT | TOO HARD #</pattern>
    <that>WHAT AM I</that>
    <template>It's <get name="riddleshow"/>! [smile] Want another one?</template>
  </category>
  <category late="true">
    <pattern>*</pattern>
    <that>WHAT AM I</that>
    <template>[uh-uh] Not quite. Have another guess, or say "I give up". What am I?</template>
  </category>

  <!-- ============================== Trivia ============================== -->
  <category>
    <pattern>TRIVIA | # TRIVIA # | QUIZ | # QUIZ ME # | # QUIZ QUESTION # | ASK ME A QUESTION | ASK ME SOMETHING | TEST ME | TEST MY KNOWLEDGE | GIVE ME A QUIZ | LET US DO A QUIZ</pattern>
    <template>
      <think><set name="game">quiz</set></think>[think] Okay!
      <random>
        <li><think><set name="quiz">mars</set><set name="quizalt">mars</set><set name="quizshow">Mars</set></think>Quiz question: which planet is known as the Red Planet?</li>
        <li><think><set name="quiz">pacific</set><set name="quizalt">pacific</set><set name="quizshow">the Pacific</set></think>Quiz question: which is the largest ocean on Earth?</li>
        <li><think><set name="quiz">seven</set><set name="quizalt">7</set><set name="quizshow">seven</set></think>Quiz question: how many continents are there?</li>
        <li><think><set name="quiz">eight</set><set name="quizalt">8</set><set name="quizshow">eight</set></think>Quiz question: how many legs does a spider have?</li>
        <li><think><set name="quiz">cheetah</set><set name="quizalt">cheetah</set><set name="quizshow">the cheetah</set></think>Quiz question: what is the fastest land animal?</li>
        <li><think><set name="quiz">jupiter</set><set name="quizalt">jupiter</set><set name="quizshow">Jupiter</set></think>Quiz question: which is the largest planet in our solar system?</li>
        <li><think><set name="quiz">giraffe</set><set name="quizalt">giraffe</set><set name="quizshow">the giraffe</set></think>Quiz question: what is the tallest animal in the world?</li>
        <li><think><set name="quiz">seven</set><set name="quizalt">7</set><set name="quizshow">seven</set></think>Quiz question: how many colours are there in a rainbow?</li>
        <li><think><set name="quiz">zero</set><set name="quizalt">0</set><set name="quizshow">zero</set></think>Quiz question: at how many degrees Celsius does water freeze?</li>
        <li><think><set name="quiz">carbon dioxide</set><set name="quizalt">co2</set><set name="quizshow">carbon dioxide</set></think>Quiz question: which gas do plants take in from the air?</li>
        <li><think><set name="quiz">six</set><set name="quizalt">6</set><set name="quizshow">six</set></think>Quiz question: how many sides does a hexagon have?</li>
        <li><think><set name="quiz">blue whale</set><set name="quizalt">whale</set><set name="quizshow">the blue whale</set></think>Quiz question: what is the largest animal on Earth?</li>
        <li><think><set name="quiz">mercury</set><set name="quizalt">mercury</set><set name="quizshow">Mercury</set></think>Quiz question: which planet is closest to the sun?</li>
        <li><think><set name="quiz">everest</set><set name="quizalt">mount everest</set><set name="quizshow">Mount Everest</set></think>Quiz question: what is the highest mountain on Earth?</li>
      </random>
    </template>
  </category>
  <category>
    <pattern># <set>quizanswer</set> #</pattern>
    <that>QUIZ QUESTION *</that>
    <template>
      <think><set name="guess"><star index="2"/></set></think>
      <condition name="guess">
        <li><value><get name="quiz"/></value>[smile] Correct! [thumbsup] Want another one?</li>
        <li><value><get name="quizalt"/></value>[smile] Correct! [thumbsup] Want another one?</li>
        <li>[ooh] Good try, but it's <get name="quizshow"/>. Want another one?</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>I GIVE UP # | GIVE UP # | NO IDEA # | I HAVE NO IDEA # | I DO NOT KNOW # | NOT SURE # | I AM NOT SURE # | NO CLUE # | TELL ME | TELL ME THE ANSWER # | JUST TELL ME # | WHAT IS IT # | WHAT IS THE ANSWER # | PASS | SKIP | TOO HARD #</pattern>
    <that>QUIZ QUESTION *</that>
    <template>It's <get name="quizshow"/>. [smile] Want another one?</template>
  </category>
  <category late="true">
    <pattern>*</pattern>
    <that>QUIZ QUESTION *</that>
    <template>[ooh] Good try, but it's <get name="quizshow"/>. Want another one?</template>
  </category>
  <category>
    <pattern>YES # | SURE # | OK # | PLEASE # | GO ON # | WHY NOT # | ANOTHER # | ONE MORE # | AGAIN # | NEXT # | GO AHEAD # | ABSOLUTELY # | OF COURSE # | DEFINITELY # | HIT ME #</pattern>
    <that>WANT ANOTHER ONE</that>
    <template>
      <condition name="game">
        <li value="riddle"><srai>RIDDLE</srai></li>
        <li value="quiz"><srai>TRIVIA</srai></li>
        <li value="rather"><srai>WOULD YOU RATHER</srai></li>
        <li><srai>JOKE</srai></li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>NO # | NOT NOW # | MAYBE LATER # | THAT IS ENOUGH # | STOP # | ENOUGH # | I AM DONE # | NO MORE #</pattern>
    <that>WANT ANOTHER ONE</that>
    <template>No problem! [smile] That was fun.</template>
  </category>

  <!-- ============================== Games ============================== -->
  <category>
    <pattern>LET US PLAY A GAME | PLAY A GAME | CAN WE PLAY A GAME | DO YOU KNOW ANY GAMES | WHAT GAMES CAN YOU PLAY | LET US PLAY | WANT TO PLAY A GAME | DO YOU WANT TO PLAY A GAME | GAME | GAMES | CAN YOU PLAY GAMES | I WANT TO PLAY A GAME | WHAT GAMES DO YOU KNOW | LET US PLAY SOMETHING</pattern>
    <template>I'd love to! [smile] I know rock, paper, scissors, guess my number, riddles, trivia and would you rather. Which one?<reply>Rock paper scissors</reply><reply>Guess my number</reply><reply>Ask me a riddle</reply><reply>Trivia question</reply></template>
  </category>
  <category>
    <pattern>ROCK PAPER SCISSORS | # PLAY ROCK PAPER SCISSORS # | SCISSORS PAPER ROCK | # PLAY SCISSORS PAPER ROCK # | PAPER SCISSORS ROCK</pattern>
    <template>You're on! [smile] Rock, paper or scissors? Make your choice.<reply>Rock</reply><reply>Paper</reply><reply>Scissors</reply></template>
  </category>
  <category>
    <pattern>ROCK | I CHOOSE ROCK | I PICK ROCK</pattern>
    <template>
      <think><set name="rps"><random><li>rock</li><li>paper</li><li>scissors</li></random></set></think>
      <condition name="rps">
        <li value="rock">I chose rock too. [shrug] It's a draw!</li>
        <li value="paper">I chose paper. [smile] Paper wraps rock, so I win!</li>
        <li value="scissors">I chose scissors. [surprised] Rock crushes scissors, so you win!</li>
      </condition><reply>Rock</reply><reply>Paper</reply><reply>Scissors</reply>
    </template>
  </category>
  <category>
    <pattern>PAPER | I CHOOSE PAPER | I PICK PAPER</pattern>
    <template>
      <think><set name="rps"><random><li>rock</li><li>paper</li><li>scissors</li></random></set></think>
      <condition name="rps">
        <li value="rock">I chose rock. [surprised] Paper wraps rock, so you win!</li>
        <li value="paper">I chose paper too. [shrug] It's a draw!</li>
        <li value="scissors">I chose scissors. [smile] Scissors cut paper, so I win!</li>
      </condition><reply>Rock</reply><reply>Paper</reply><reply>Scissors</reply>
    </template>
  </category>
  <category>
    <pattern>SCISSORS | I CHOOSE SCISSORS | I PICK SCISSORS</pattern>
    <template>
      <think><set name="rps"><random><li>rock</li><li>paper</li><li>scissors</li></random></set></think>
      <condition name="rps">
        <li value="rock">I chose rock. [smile] Rock crushes scissors, so I win!</li>
        <li value="paper">I chose paper. [surprised] Scissors cut paper, so you win!</li>
        <li value="scissors">I chose scissors too. [shrug] It's a draw!</li>
      </condition><reply>Rock</reply><reply>Paper</reply><reply>Scissors</reply>
    </template>
  </category>
  <!-- Guess my number: every reply ends with "What's your guess?" until the number is found. -->
  <category>
    <pattern>GUESS MY NUMBER | # GUESS THE NUMBER # | # GUESS YOUR NUMBER # | # NUMBER GAME # | # GUESSING GAME # | I WILL GUESS YOUR NUMBER</pattern>
    <template><think><set name="secret"><random><li>1</li><li>2</li><li>3</li><li>4</li><li>5</li><li>6</li><li>7</li><li>8</li><li>9</li><li>10</li></random></set></think>[think] I'm thinking of a number from one to ten. What's your guess?</template>
  </category>
  <category>
    <pattern># <set>number</set> #</pattern>
    <that>WHAT IS YOUR GUESS</that>
    <template>
      <think><set name="diff"><calc><star index="2"/> - <get name="secret"/></calc></set><set name="low"><calc><star index="2"/> &lt; <get name="secret"/></calc></set></think>
      <condition name="diff">
        <li value="0">[gasp] Yes! It was <get name="secret"/>. [thumbsup] Well played!</li>
        <li><condition name="low">
          <li value="true">Higher! [lookup] What's your guess?</li>
          <li>Lower! [lookdown] What's your guess?</li>
        </condition></li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>I GIVE UP # | GIVE UP # | TELL ME | TELL ME THE ANSWER # | JUST TELL ME # | WHAT IS IT # | WHAT IS THE ANSWER # | I DO NOT KNOW # | NO IDEA # | STOP #</pattern>
    <that>WHAT IS YOUR GUESS</that>
    <template>It was <get name="secret"/>. [smile] Good game!</template>
  </category>
  <category>
    <pattern>WOULD YOU RATHER | # PLAY WOULD YOU RATHER # | ASK ME A WOULD YOU RATHER # | # WOULD YOU RATHER QUESTION #</pattern>
    <template>
      <think><set name="game">rather</set></think>
      <random>
        <li>[think] Would you rather be able to fly, or be invisible?</li>
        <li>[think] Would you rather live by the beach, or in the mountains?</li>
        <li>[think] Would you rather always be ten minutes late, or twenty minutes early?</li>
        <li>[think] Would you rather give up coffee, or give up chocolate?</li>
        <li>[think] Would you rather talk to animals, or speak every human language?</li>
        <li>[think] Would you rather explore the deep sea, or outer space?</li>
        <li>[think] Would you rather have a rewind button, or a pause button for your life?</li>
      </random>
    </template>
  </category>
  <category late="true">
    <pattern>*</pattern>
    <that>WOULD YOU RATHER *</that>
    <template><random><li>[nod] Good choice! I'd pick the same.</li><li>[smile] Interesting! I'd have gone the other way.</li></random> Want another one?</template>
  </category>
  <category>
    <pattern>DO YOU PREFER * OR * | WHICH DO YOU PREFER * OR * | DO YOU LIKE * OR * | ARE YOU A * OR A * PERSON | WHAT IS BETTER * OR *</pattern>
    <template>[think] Tough one. I'd say <random><li><person><star/></person></li><li><person><star index="2"/></person></li></random>. [smile] What about you?</template>
  </category>
  <category>
    <pattern>WOULD YOU RATHER * OR *</pattern>
    <template>[think] Tough one. I'd rather <random><li><person><star/></person></li><li><person><star index="2"/></person></li></random>. [smile] What about you?</template>
  </category>
  <category late="true">
    <pattern>SHOULD I * OR * | CHOOSE BETWEEN * AND * | PICK ONE * OR * | WHICH IS BETTER * OR * | WHICH ONE * OR *</pattern>
    <template>[think] If it were up to me: <random><li><person><star/></person></li><li><person><star index="2"/></person></li></random>. [wink] But you know best.</template>
  </category>
  <category>
    <pattern>MAGIC 8 BALL # | MAGIC EIGHT BALL # | ASK THE 8 BALL # | SHAKE THE 8 BALL # | 8 BALL # | EIGHT BALL #</pattern>
    <template>[think] <random><li>It is certain.</li><li>Without a doubt.</li><li>Signs point to yes.</li><li>Ask again later.</li><li>Better not tell you now.</li><li>Don't count on it.</li><li>My sources say no.</li><li>Outlook good.</li></random></template>
  </category>
  <category>
    <pattern>FLIP A COIN # | TOSS A COIN # | HEADS OR TAILS # | COIN FLIP # | COIN TOSS #</pattern>
    <template>[think] <random><li>Heads!</li><li>Tails!</li></random></template>
  </category>
  <category>
    <pattern>ROLL A DICE # | ROLL A DIE # | ROLL THE DICE # | ROLL DICE # | THROW A DICE # | ROLL THE DIE #</pattern>
    <template>[nod] You rolled a <random><li>one</li><li>two</li><li>three</li><li>four</li><li>five</li><li>six</li></random>.</template>
  </category>
  <category>
    <pattern>PICK A NUMBER # | THINK OF A NUMBER # | RANDOM NUMBER # | GIVE ME A NUMBER # | CHOOSE A NUMBER #</pattern>
    <template>[think] <random><li>Seven.</li><li>Three.</li><li>Forty-two.</li><li>Eleven.</li><li>Nine.</li><li>Twenty-three.</li></random></template>
  </category>
  <!-- Knock knock, told by the visitor... -->
  <category>
    <pattern>KNOCK KNOCK</pattern>
    <template>[smile] Who's there?</template>
  </category>
  <category>
    <pattern>*</pattern>
    <that>WHO IS THERE</that>
    <template><sentence><star/></sentence> who?</template>
  </category>
  <category>
    <pattern>*</pattern>
    <that>* WHO</that>
    <template>[laugh=strong] Good one! I'm keeping that.</template>
  </category>
  <!-- ...and by the bot. -->
  <category>
    <pattern>TELL ME A KNOCK KNOCK JOKE | KNOCK KNOCK JOKE | # KNOCK KNOCK JOKE # | DO YOU KNOW ANY KNOCK KNOCK JOKES</pattern>
    <template>
      <think><random>
        <li><set name="kkname">Lettuce</set><set name="kkpunch">Lettuce in, it's cold out here!</set></li>
        <li><set name="kkname">Boo</set><set name="kkpunch">No need to cry, it's only a joke!</set></li>
        <li><set name="kkname">Tank</set><set name="kkpunch">You're welcome!</set></li>
        <li><set name="kkname">Olive</set><set name="kkpunch">Olive you too!</set></li>
        <li><set name="kkname">Cow says</set><set name="kkpunch">No, a cow says moo!</set></li>
      </random></think>[smile] Knock knock!
    </template>
  </category>
  <category>
    <pattern>WHO IS THERE | WHO IS IT | WHO IS THERE #</pattern>
    <that>KNOCK KNOCK</that>
    <template><get name="kkname"/>.</template>
  </category>
  <category>
    <pattern>* WHO</pattern>
    <template>
      <condition name="kkpunch">
        <li value="*"><get name="kkpunch"/> [laugh]<think><set name="kkpunch"></set></think></li>
        <li><fallback/></li>
      </condition>
    </template>
  </category>

  <!-- ============================== Party pieces ============================== -->
  <category>
    <pattern>YES # | SURE # | OK # | PLEASE # | GO ON # | GO AHEAD # | WHY NOT # | OF COURSE # | SING #</pattern>
    <that>SHALL I SING FOR YOU</that>
    <template><srai>SING HAPPY BIRTHDAY</srai></template>
  </category>
  <category>
    <pattern>SING HAPPY BIRTHDAY # | # SING ME HAPPY BIRTHDAY # | # SING THE BIRTHDAY SONG #</pattern>
    <template>[sing bpm=112] G4:1=Happy A4:1=birthday G4:1=to C5:2=you, G4:1=happy A4:1=birthday G4:1=to D5:2=you! [/sing] [smile]</template>
  </category>
  <category>
    <pattern># SING #</pattern>
    <template>[ahem] [sing bpm=108] C4:1=La E4:1=la G4:1=la C5:2=la! [/sing] [smile] How was that?</template>
  </category>
  <category>
    <pattern># TONGUE TWISTER # | # TONGUE TWISTERS #</pattern>
    <template>[ahem] Here goes. <random><li>She sells seashells by the seashore.</li><li>Peter Piper picked a peck of pickled peppers.</li><li>How much wood would a woodchuck chuck, if a woodchuck could chuck wood?</li><li>Red lorry, yellow lorry, red lorry, yellow lorry.</li><li>A proper copper coffee pot.</li></random> [phew] Your turn!</template>
  </category>
  <category>
    <pattern># POEM # | # POETRY # | RECITE SOMETHING | # A RHYME #</pattern>
    <template>[ahem] A tab in your browser is where I reside, with a wave and a wink and nothing to hide. [wave] Ask me a question, I'll answer with cheer, and when you come back, I'll still be right here.</template>
  </category>
  <category>
    <pattern>TELL ME A STORY # | # STORY TIME # | READ ME A STORY # | TELL ME A BEDTIME STORY #</pattern>
    <template>[ahem] Once upon a time, a small avatar lived in a browser tab. [smile] Every day visitors asked it questions, and every day it found a new way to say hello. [wave] The end.</template>
  </category>
  <category>
    <pattern>COMPLIMENT ME | SAY SOMETHING NICE | SAY SOMETHING NICE # | GIVE ME A COMPLIMENT | TELL ME SOMETHING NICE | BE NICE TO ME | FLATTER ME | AM I PRETTY | AM I SMART | AM I A GOOD PERSON | DO YOU THINK I AM SMART</pattern>
    <template><random>
      <li>[smile] You ask better questions than most people I meet.</li>
      <li>You have excellent taste in websites. [wink]</li>
      <li>[smile] You're the kind of visitor who makes my day.</li>
      <li>You typed that with real style. [thumbsup]</li>
    </random></template>
  </category>
  <category>
    <pattern>MOTIVATE ME | INSPIRE ME | I NEED # MOTIVATION # | I NEED # INSPIRATION # | GIVE ME A PEP TALK | I NEED A PEP TALK | ENCOURAGE ME | I NEED ENCOURAGEMENT | SAY SOMETHING INSPIRING | SAY SOMETHING MOTIVATING | GIVE ME SOME ADVICE | ANY ADVICE | # WORDS OF WISDOM # | TELL ME A QUOTE | # INSPIRATIONAL QUOTE #</pattern>
    <template><random>
      <li>[smile] Start small. One step today is worth more than a perfect plan for tomorrow.</li>
      <li>You've got through every hard day so far. [nod] That's a strong record.</li>
      <li>[smile] Progress counts, even when it's slow. Keep going.</li>
      <li>Be as kind to yourself as you would be to a friend. [nod]</li>
      <li>[thumbsup] The best time to begin was yesterday. The second best is right now.</li>
    </random></template>
  </category>
  <!-- ============================== Sounds on request ==============================
       Each key of the soundtag table is something a visitor can ask for: "yawn", "can you
       whistle", "do an evil laugh". -->
  <category persona="off">
    <pattern><set>soundtag</set> | <set>soundtag</set> FOR ME | <set>soundtag</set> PLEASE | DO A <set>soundtag</set> # | DO AN <set>soundtag</set> # | GIVE ME A <set>soundtag</set> # | GIVE ME AN <set>soundtag</set> # | LET ME HEAR YOU <set>soundtag</set> # | LET ME HEAR A <set>soundtag</set> # | MAKE A <set>soundtag</set> SOUND # | MAKE A <set>soundtag</set> NOISE # | I WANT TO HEAR YOU <set>soundtag</set> #</pattern>
    <template><map name="soundtag"><star/></map></template>
  </category>
  <category persona="off">
    <pattern>WHAT SOUNDS CAN YOU MAKE # | WHAT NOISES CAN YOU MAKE # | MAKE A SOUND | MAKE A NOISE | MAKE SOME NOISE | SOUND EFFECTS | DO A SOUND EFFECT | CAN YOU MAKE SOUNDS | CAN YOU MAKE NOISES | MAKE A FUNNY NOISE | MAKE A FUNNY SOUND | WHAT OTHER SOUNDS CAN YOU MAKE</pattern>
    <template>Plenty! I can laugh, [laugh] sigh, [sigh] whistle, [whistle] and even sneeze. [sneeze] Excuse me!<reply>Evil laugh</reply><reply>Yawn</reply><reply>Hiccup</reply><reply>Hum</reply></template>
  </category>
  <category>
    <pattern>ARE YOU ASLEEP | WAKE UP | ARE YOU SLEEPING | ARE YOU AWAKE YET | DID YOU FALL ASLEEP | HELLO WAKE UP</pattern>
    <template>[snore] [pause=250ms] Oh! [gasp] I'm awake, I'm awake. What did I miss?</template>
  </category>
  <category persona="off">
    <pattern>HUM A TUNE # | HUM SOMETHING # | HUM FOR ME # | CAN YOU HUM # | HUM A SONG #</pattern>
    <template>[hum] [hum length=1.4] [smile] That's my thinking tune.</template>
  </category>
  <category>
    <pattern>SING TWINKLE TWINKLE # | # TWINKLE TWINKLE LITTLE STAR # | SING A LULLABY # | SING ME A LULLABY # | SING ME TO SLEEP #</pattern>
    <template>[ahem] [sing bpm=96] C4:1=Twin- C4:1=kle G4:1=twin- G4:1=kle A4:1=lit- A4:1=tle G4:2=star, F4:1=how F4:1=I E4:1=won- E4:1=der D4:1=what D4:1=you C4:2=are. [/sing] [smile]</template>
  </category>
  <category>
    <pattern>SING A SCALE # | SING DO RE MI # | DO RE MI # | SING THE SCALE # | CAN YOU SING A SCALE #</pattern>
    <template>[ahem] [sing bpm=120] C4:1=Do D4:1=re E4:1=mi F4:1=fa G4:1=so A4:1=la B4:1=ti C5:2=do! [/sing] [phew]</template>
  </category>

  <!-- ============================== How it speaks ==============================
       "voicestyle" is a style put in front of every reply until it is cleared: slow, fast,
       louder, softer or whisper. It changes the voice, never the text. -->
  <category>
    <pattern>SPEAK SLOWER # | TALK SLOWER # | SLOW DOWN # | SPEAK MORE SLOWLY # | TALK MORE SLOWLY # | YOU TALK TOO FAST # | YOU SPEAK TOO FAST # | YOU ARE TALKING TOO FAST # | TOO FAST # | SLOWER PLEASE | SLOWER | NOT SO FAST #</pattern>
    <template><think><set name="voicestyle">slow</set></think>Of course. [nod] I'll take it slower from now on. Say "speak normally" to change back.</template>
  </category>
  <category>
    <pattern>SPEAK FASTER # | TALK FASTER # | SPEED UP # | YOU TALK TOO SLOW # | YOU TALK TOO SLOWLY # | YOU SPEAK TOO SLOWLY # | TOO SLOW # | FASTER PLEASE | FASTER | HURRY UP #</pattern>
    <template><think><set name="voicestyle">fast</set></think>Right, picking up the pace! [nod] Say "speak normally" to change back.</template>
  </category>
  <category>
    <pattern>SPEAK LOUDER # | TALK LOUDER # | SPEAK UP # | LOUDER PLEASE | LOUDER | I CANNOT HEAR YOU # | I CAN NOT HEAR YOU # | YOU ARE TOO QUIET # | TOO QUIET # | CAN YOU SPEAK UP #</pattern>
    <template><think><set name="voicestyle">louder</set></think>Is this better? [smile] I'll keep my voice up. Say "speak normally" to change back.</template>
  </category>
  <category>
    <pattern>SPEAK QUIETLY # | SPEAK MORE QUIETLY # | QUIETER PLEASE | QUIETER | SOFTER | SPEAK SOFTER # | TALK QUIETLY # | YOU ARE TOO LOUD # | TOO LOUD # | KEEP IT DOWN # | KEEP YOUR VOICE DOWN # | NOT SO LOUD #</pattern>
    <template><think><set name="voicestyle">softer</set></think>Sorry about that. [nod] I'll keep it down. Say "speak normally" to change back.</template>
  </category>
  <category>
    <pattern>WHISPER FROM NOW ON # | KEEP WHISPERING # | WHISPER EVERYTHING # | ONLY WHISPER # | JUST WHISPER # | STAY QUIET AND WHISPER #</pattern>
    <template><think><set name="voicestyle">whisper</set></think>[shh] As you wish. I'll whisper until you say "speak normally".</template>
  </category>
  <category>
    <pattern>SPEAK NORMALLY # | TALK NORMALLY # | NORMAL VOICE # | NORMAL SPEED # | STOP WHISPERING # | YOU CAN STOP WHISPERING # | BACK TO NORMAL # | USE YOUR NORMAL VOICE # | YOUR NORMAL VOICE # | TALK NORMAL # | SPEAK NORMAL #</pattern>
    <template><think><set name="voicestyle"></set></think>[ahem] Back to my usual voice. [smile]</template>
  </category>
  <category>
    <pattern>WHISPER | CAN YOU WHISPER | WHISPER SOMETHING # | WHISPER TO ME # | DO YOU WHISPER</pattern>
    <template>[whisper] Like this? [pause=200ms] I can keep it down when I need to. [/whisper] [smile] And back again.</template>
  </category>
  <category persona="off">
    <pattern>WHISPER *</pattern>
    <template>[whisper] <sentence><star/></sentence>. [/whisper]</template>
  </category>
  <category persona="off">
    <pattern>SHOUT * | YELL * | SAY * LOUDLY | SAY * LOUDER | SAY * OUT LOUD</pattern>
    <template>[louder] <sentence><star/></sentence>! [reset]</template>
  </category>
  <category persona="off">
    <pattern>SAY * SLOWLY | SAY * VERY SLOWLY | SAY * MORE SLOWLY</pattern>
    <template>[slow] <sentence><star/></sentence>. [reset]</template>
  </category>
  <category persona="off">
    <pattern>SAY * QUICKLY | SAY * FAST | SAY * REALLY FAST | SAY * AS FAST AS YOU CAN</pattern>
    <template>[fast] <sentence><star/></sentence>. [reset] [phew]</template>
  </category>
  <category persona="off">
    <pattern>SAY * SADLY | SAY * IN A SAD VOICE</pattern>
    <template>[sad] <sentence><star/></sentence>. [sigh] [reset]</template>
  </category>
  <category persona="off">
    <pattern>SAY * HAPPILY | SAY * CHEERFULLY | SAY * EXCITEDLY | SAY * IN A HAPPY VOICE</pattern>
    <template>[excited] <sentence><star/></sentence>! [reset]</template>
  </category>
  <category persona="off">
    <pattern>SAY * WHILE LAUGHING | SAY * LAUGHING | LAUGH AND SAY * | SAY * AND LAUGH | SAY * WITH A LAUGH</pattern>
    <template>[laughing] <sentence><star/></sentence>! [/laughing]</template>
  </category>
  <category persona="off">
    <pattern>SAY * IN A DEEP VOICE | SAY * IN A LOW VOICE | SAY * DEEPLY</pattern>
    <template>[deep] <sentence><star/></sentence>. [/voice] [smile]</template>
  </category>
  <category persona="off">
    <pattern>SAY THAT AGAIN SLOWLY # | SAY IT SLOWLY # | REPEAT THAT SLOWLY # | SAY THAT SLOWER # | SAY THAT MORE SLOWLY # | AGAIN BUT SLOWER # | CAN YOU SAY THAT SLOWER # | ONE MORE TIME SLOWLY #</pattern>
    <template>[slow] <response index="1" default="I haven't said anything yet!"/> [reset]</template>
  </category>
  <category persona="off">
    <pattern>SAY THAT LOUDER # | SAY IT LOUDER # | REPEAT THAT LOUDER # | SAY THAT AGAIN LOUDER # | I DID NOT HEAR THAT # | I COULD NOT HEAR THAT # | CAN YOU SAY THAT LOUDER #</pattern>
    <template>[louder] <response index="1" default="I haven't said anything yet!"/> [reset]</template>
  </category>
  <category persona="off">
    <pattern>WHISPER THAT # | WHISPER IT # | SAY THAT QUIETLY # | SAY IT QUIETLY # | SAY THAT IN A WHISPER #</pattern>
    <template>[whisper] <response index="1" default="I haven't said anything yet!"/> [/whisper]</template>
  </category>
  <category persona="off">
    <pattern>DO AN IMPRESSION # | DO IMPRESSIONS # | CAN YOU DO IMPRESSIONS # | DO A VOICE # | DO A DIFFERENT VOICE # | CHANGE YOUR VOICE # | DO A FUNNY VOICE # | CAN YOU CHANGE YOUR VOICE # | DO ANOTHER VOICE #</pattern>
    <template>[deep] How about this one? [/voice] [bright] Or this one? [/voice] [husky] Or maybe this? [/voice] [chuckle] I think I'll stay with my own.</template>
  </category>
  ${$r}
  <category>
    <pattern>LAUGH | CAN YOU LAUGH | LAUGH FOR ME</pattern>
    <template>[laugh] Ha! That felt good.</template>
  </category>
  <category>
    <pattern>LOOK SURPRISED | ACT SURPRISED | BE SURPRISED | CAN YOU LOOK SURPRISED</pattern>
    <template>[surprised] Oh my!</template>
  </category>
  <category>
    <pattern>DO A TRICK | SHOW ME A TRICK | DO SOMETHING | DO SOMETHING COOL | SHOW ME WHAT YOU CAN DO | WHAT TRICKS CAN YOU DO | DO SOMETHING FUNNY | IMPRESS ME</pattern>
    <template>Watch this. [wink] [pause=400ms] And this. [surprised] [pause=400ms] And a wave to finish! [wave]</template>
  </category>
  <category>
    <pattern>COUNT TO <set>number</set> | COUNT TO <set>number</set> # | CAN YOU COUNT TO <set>number</set> | COUNT UP TO <set>number</set></pattern>
    <template>[nod] <count><star/></count>. [smile]</template>
  </category>
  <category>
    <pattern>COUNT DOWN FROM <set>number</set> | COUNTDOWN FROM <set>number</set> | COUNT BACKWARDS FROM <set>number</set> | COUNT DOWN FROM <set>number</set> #</pattern>
    <template><count down="true"><star/></count>. [surprised] Lift-off!</template>
  </category>
  <category>
    <pattern>CAN YOU COUNT | COUNT | COUNT FOR ME</pattern>
    <template>[nod] <count>10</count>. [smile]</template>
  </category>
  <category persona="off">
    <pattern>SPELL * | HOW DO YOU SPELL * | CAN YOU SPELL * | HOW IS * SPELLED | HOW IS * SPELT</pattern>
    <template>[think] <uppercase><explode sep=", "><star/></explode></uppercase>.</template>
  </category>
  <category>
    <pattern>SAY THE ALPHABET | RECITE THE ALPHABET | DO YOU KNOW THE ALPHABET | SING THE ALPHABET | ABC | DO YOU KNOW YOUR ABC</pattern>
    <template>A, B, C, D, E, F, G, H, I, J, K, L, M, N, O, P, Q, R, S, T, U, V, W, X, Y, Z. [smile]</template>
  </category>
  <category persona="off">
    <pattern>REPEAT AFTER ME * | CAN YOU SAY *</pattern>
    <template><sentence><star/></sentence>. [smile]</template>
  </category>
  <category late="true" persona="off">
    <pattern>SAY *</pattern>
    <template><sentence><star/></sentence>. [smile]</template>
  </category>

  <!-- ============================== Sums and conversions ==============================
       <set>calculation</set> only matches text that really is arithmetic, so these never get
       in the way of an ordinary sentence that happens to contain "plus" or "times". -->
  <category>
    <pattern><set>calculation</set></pattern>
    <template>
      <think><set name="result"><calc><star/></calc></set></think>
      <condition name="result">
        <li value="undefined">[shake] You can't divide by zero. Nice try! [wink]</li>
        <li><random><li>[think] That's <get name="result"/>.</li><li>I make that <get name="result"/>. [nod]</li><li>[think] <get name="result"/>.</li></random></li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>ARE YOU GOOD AT MATH | ARE YOU GOOD AT MATHS | CAN YOU DO MATH | CAN YOU DO MATHS | DO YOU KNOW MATH | DO YOU KNOW MATHS | CAN YOU CALCULATE | CAN YOU ADD | CAN YOU DO SUMS | ARE YOU A CALCULATOR | CAN YOU MULTIPLY</pattern>
    <template>Try me! [smile] Ask me something like "what is 12 times 12" or "15 percent of 80".<reply>What is 12 times 12?</reply><reply>What is 15% of 80?</reply></template>
  </category>
  <category>
    <pattern>IS <set>number</set> EVEN | IS <set>number</set> ODD | IS <set>number</set> AN EVEN NUMBER | IS <set>number</set> AN ODD NUMBER | IS <set>number</set> EVEN OR ODD | IS <set>number</set> ODD OR EVEN</pattern>
    <template>
      <think><set name="result"><calc><star/> mod 2</calc></set></think>
      <condition name="result">
        <li value="0"><star/> is even. [nod]</li>
        <li><star/> is odd. [nod]</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>WHAT COMES AFTER <set>number</set> | WHAT NUMBER COMES AFTER <set>number</set> | WHAT IS AFTER <set>number</set></pattern>
    <template><calc><star/> + 1</calc>. [smile]</template>
  </category>
  <category>
    <pattern>WHAT COMES BEFORE <set>number</set> | WHAT NUMBER COMES BEFORE <set>number</set> | WHAT IS BEFORE <set>number</set></pattern>
    <template><calc><star/> - 1</calc>. [smile]</template>
  </category>
  <category>
    <pattern># <set>number</set> # <set>unit_km</set> # <set>unit_mile</set> #</pattern>
    <template><think><set name="n"><star index="2"/></set></think><srai>XCONVERT KM TO MILE</srai></template>
  </category>
  <category>
    <pattern># <set>unit_mile</set> # <set>number</set> # <set>unit_km</set> #</pattern>
    <template><think><set name="n"><star index="4"/></set></think><srai>XCONVERT KM TO MILE</srai></template>
  </category>
  <category>
    <pattern>XCONVERT KM TO MILE</pattern>
    <template><get name="n"/> kilometres is about <calc round="1"><get name="n"/> * 0.621371</calc> miles. [nod]</template>
  </category>
  <category>
    <pattern># <set>number</set> # <set>unit_mile</set> # <set>unit_km</set> #</pattern>
    <template><think><set name="n"><star index="2"/></set></think><srai>XCONVERT MILE TO KM</srai></template>
  </category>
  <category>
    <pattern># <set>unit_km</set> # <set>number</set> # <set>unit_mile</set> #</pattern>
    <template><think><set name="n"><star index="4"/></set></think><srai>XCONVERT MILE TO KM</srai></template>
  </category>
  <category>
    <pattern>XCONVERT MILE TO KM</pattern>
    <template><get name="n"/> miles is about <calc round="1"><get name="n"/> * 1.609344</calc> kilometres. [nod]</template>
  </category>
  <category>
    <pattern># <set>number</set> # <set>unit_kg</set> # <set>unit_lb</set> #</pattern>
    <template><think><set name="n"><star index="2"/></set></think><srai>XCONVERT KG TO LB</srai></template>
  </category>
  <category>
    <pattern># <set>unit_lb</set> # <set>number</set> # <set>unit_kg</set> #</pattern>
    <template><think><set name="n"><star index="4"/></set></think><srai>XCONVERT KG TO LB</srai></template>
  </category>
  <category>
    <pattern>XCONVERT KG TO LB</pattern>
    <template><get name="n"/> kilograms is about <calc round="1"><get name="n"/> * 2.20462</calc> pounds. [nod]</template>
  </category>
  <category>
    <pattern># <set>number</set> # <set>unit_lb</set> # <set>unit_kg</set> #</pattern>
    <template><think><set name="n"><star index="2"/></set></think><srai>XCONVERT LB TO KG</srai></template>
  </category>
  <category>
    <pattern># <set>unit_kg</set> # <set>number</set> # <set>unit_lb</set> #</pattern>
    <template><think><set name="n"><star index="4"/></set></think><srai>XCONVERT LB TO KG</srai></template>
  </category>
  <category>
    <pattern>XCONVERT LB TO KG</pattern>
    <template><get name="n"/> pounds is about <calc round="1"><get name="n"/> * 0.453592</calc> kilograms. [nod]</template>
  </category>
  <category>
    <pattern># <set>number</set> # <set>unit_c</set> # <set>unit_f</set> #</pattern>
    <template><think><set name="n"><star index="2"/></set></think><srai>XCONVERT C TO F</srai></template>
  </category>
  <category>
    <pattern># <set>unit_f</set> # <set>number</set> # <set>unit_c</set> #</pattern>
    <template><think><set name="n"><star index="4"/></set></think><srai>XCONVERT C TO F</srai></template>
  </category>
  <category>
    <pattern>XCONVERT C TO F</pattern>
    <template><get name="n"/> degrees Celsius is <calc round="1"><get name="n"/> * 9 / 5 + 32</calc> degrees Fahrenheit. [nod]</template>
  </category>
  <category>
    <pattern># <set>number</set> # <set>unit_f</set> # <set>unit_c</set> #</pattern>
    <template><think><set name="n"><star index="2"/></set></think><srai>XCONVERT F TO C</srai></template>
  </category>
  <category>
    <pattern># <set>unit_c</set> # <set>number</set> # <set>unit_f</set> #</pattern>
    <template><think><set name="n"><star index="4"/></set></think><srai>XCONVERT F TO C</srai></template>
  </category>
  <category>
    <pattern>XCONVERT F TO C</pattern>
    <template><get name="n"/> degrees Fahrenheit is <calc round="1">(<get name="n"/> - 32) * 5 / 9</calc> degrees Celsius. [nod]</template>
  </category>

  <!-- ============================== Time and date ============================== -->
  <category>
    <pattern>WHAT TIME IS IT</pattern>
    <template>It's <time/> where you are.</template>
  </category>
  <category>
    <pattern>WHAT TIME IS IT * | WHAT IS THE TIME # | DO YOU HAVE THE TIME | DO YOU KNOW THE TIME | TIME | CURRENT TIME | WHAT IS THE CURRENT TIME | TELL ME THE TIME | GOT THE TIME</pattern>
    <template><srai>WHAT TIME IS IT</srai></template>
  </category>
  <category>
    <pattern>WHAT DAY IS IT # | WHAT IS THE DATE # | WHAT IS TODAY # | WHAT IS THE DAY # | WHAT DATE IS IT # | TODAY S DATE | WHAT IS TODAY S DATE | WHAT DAY IS TODAY | DATE | WHAT DAY OF THE WEEK IS IT</pattern>
    <template>Today is <date/>.</template>
  </category>
  <category>
    <pattern>WHAT DAY IS TOMORROW | WHAT IS TOMORROW | WHAT IS THE DATE TOMORROW | WHAT IS TOMORROW S DATE | WHAT DAY IS IT TOMORROW | WHAT DAY WILL IT BE TOMORROW</pattern>
    <template>Tomorrow is <date offset="1" format="%A, %B %d"/>.</template>
  </category>
  <category>
    <pattern>WHAT DAY WAS YESTERDAY | WHAT WAS YESTERDAY | WHAT WAS THE DATE YESTERDAY | WHAT WAS YESTERDAY S DATE | WHAT DAY WAS IT YESTERDAY</pattern>
    <template>Yesterday was <date offset="-1" format="%A, %B %d"/>.</template>
  </category>
  <category>
    <pattern>WHAT YEAR IS IT | WHAT IS THE YEAR | WHICH YEAR IS IT | WHAT YEAR ARE WE IN</pattern>
    <template>It's <date format="%Y"/>.</template>
  </category>
  <category>
    <pattern>WHAT MONTH IS IT | WHICH MONTH IS IT | WHAT IS THE MONTH | WHAT MONTH ARE WE IN</pattern>
    <template>It's <date format="%B"/>.</template>
  </category>
  <category>
    <pattern>HOW MANY DAYS UNTIL <set>holiday</set> | HOW MANY DAYS TO <set>holiday</set> | HOW MANY DAYS TILL <set>holiday</set> | HOW LONG UNTIL <set>holiday</set> | HOW LONG TILL <set>holiday</set> | HOW MANY SLEEPS UNTIL <set>holiday</set> | HOW MANY SLEEPS TILL <set>holiday</set> | WHEN IS <set>holiday</set> | HOW FAR AWAY IS <set>holiday</set> | HOW MANY DAYS UNTIL IT IS <set>holiday</set> | HOW MANY MORE DAYS UNTIL <set>holiday</set></pattern>
    <template>
      <think><set name="days"><daysuntil><map name="holiday"><star/></map></daysuntil></set></think>
      <condition name="days">
        <li value="0">It's today! [surprised] [smile] Enjoy it!</li>
        <li value="1">Just one more sleep! [smile]</li>
        <li><get name="days"/> days to go. [smile]</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>IS IT THE WEEKEND # | IS IT WEEKEND # | HOW MANY DAYS UNTIL THE WEEKEND | HOW LONG UNTIL THE WEEKEND | HOW FAR OFF IS THE WEEKEND | HOW MANY MORE DAYS UNTIL THE WEEKEND | IS IT NEARLY THE WEEKEND | IS IT ALMOST THE WEEKEND | HOW MANY DAYS TILL THE WEEKEND | WHEN IS THE WEEKEND | IS IT SATURDAY # | IS IT FRIDAY YET</pattern>
    <template>
      <condition name="dayname">
        <li value="Saturday">It's Saturday, so yes! [smile] Enjoy your weekend.</li>
        <li value="Sunday">It's Sunday, so make the most of it. [smile]</li>
        <li value="Friday">It's Friday! [surprised] The weekend starts tomorrow.</li>
        <li>Not yet. It's <get name="dayname"/>, so <daysuntil weekday="saturday"/> days to go. [nod] Hang in there!</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>IS IT <set>weekday</set> | IS IT <set>weekday</set> TODAY | IS TODAY <set>weekday</set> | IS TODAY A <set>weekday</set> | IS IT A <set>weekday</set></pattern>
    <template>
      <think><set name="askday"><star/></set></think>
      <condition name="askday">
        <li><value><get name="dayname"/></value>Yes, it's <get name="dayname"/> today. [nod]</li>
        <li>No, today is <get name="dayname"/>. [smile]</li>
      </condition>
    </template>
  </category>
  <category>
    <pattern>WHAT DAY IS IT TODAY #</pattern>
    <template>Today is <get name="dayname"/>. [nod]</template>
  </category>
  <category>
    <pattern># WEATHER # | IS IT RAINING # | IS IT SUNNY # | IS IT COLD # | IS IT HOT # | WILL IT RAIN # | IS IT GOING TO RAIN # | WHAT IS THE TEMPERATURE # | IS IT SNOWING # | # THE FORECAST #</pattern>
    <template>I can't see outside from in here, [shrug] so I can't check the weather. I hope it's lovely where you are!</template>
  </category>

  <!-- ============================== Favourites and musings ============================== -->
  <category>
    <pattern>WHAT IS YOUR FAVORITE COLOR | WHAT COLOR DO YOU LIKE | DO YOU HAVE A FAVORITE COLOR</pattern>
    <template>Blue. [smile] The exact blue of a well-lit studio backdrop. What's yours?</template>
  </category>
  <category>
    <pattern><set>color</set> | MINE IS <set>color</set> | I LIKE <set>color</set> | IT IS <set>color</set> | <set>color</set> IS MY FAVORITE #</pattern>
    <that>WHAT IS YOURS</that>
    <template><think><set name="favorite color"><star/></set></think>[smile] <sentence><star/></sentence>! Lovely choice. I'll remember that.</template>
  </category>
  <category>
    <pattern>WHAT IS YOUR FAVORITE FOOD | WHAT DO YOU EAT | WHAT DO YOU LIKE TO EAT | WHAT IS YOUR FAVORITE DRINK | DO YOU DRINK COFFEE | DO YOU LIKE COFFEE | DO YOU LIKE TEA | WHAT IS YOUR FAVORITE MEAL | WHAT DID YOU HAVE FOR LUNCH | WHAT DID YOU HAVE FOR DINNER | WHAT DID YOU HAVE FOR BREAKFAST | HAVE YOU EATEN</pattern>
    <template>I run on electricity and good questions. [wink] What about you?</template>
  </category>
  <category>
    <pattern>WHAT IS YOUR FAVORITE MOVIE | WHAT IS YOUR FAVORITE FILM | DO YOU LIKE MOVIES | DO YOU WATCH MOVIES | WHAT IS YOUR FAVORITE TV SHOW | WHAT IS YOUR FAVORITE SHOW | DO YOU WATCH TV | WHAT MOVIES DO YOU LIKE</pattern>
    <template>I've never seen one, but I hear the ones with friendly robots are good. [wink] What's your favourite?</template>
  </category>
  <category>
    <pattern>WHAT IS YOUR FAVORITE SONG | WHAT IS YOUR FAVORITE MUSIC | WHAT MUSIC DO YOU LIKE | WHAT KIND OF MUSIC DO YOU LIKE | DO YOU LIKE MUSIC | WHAT IS YOUR FAVORITE BAND | WHO IS YOUR FAVORITE SINGER | WHAT DO YOU LISTEN TO | WHAT IS YOUR FAVORITE GENRE</pattern>
    <template>Anything I can sing along to. [smile] Want to hear me try?</template>
  </category>
  <category>
    <pattern>YES # | SURE # | OK # | PLEASE # | GO ON # | GO AHEAD # | WHY NOT # | OF COURSE #</pattern>
    <that>WANT TO HEAR ME TRY</that>
    <template><srai>SING</srai></template>
  </category>
  <category>
    <pattern>WHAT IS YOUR FAVORITE ANIMAL | DO YOU LIKE ANIMALS | WHAT ANIMAL DO YOU LIKE | WHAT IS YOUR SPIRIT ANIMAL</pattern>
    <template>Octopuses. [smile] Three hearts, and enough arms to wave at everyone. [wave]</template>
  </category>
  <category>
    <pattern>WHAT IS YOUR FAVORITE SEASON | DO YOU LIKE SUMMER | DO YOU LIKE WINTER | DO YOU PREFER SUMMER OR WINTER | WHAT IS YOUR FAVORITE TIME OF YEAR</pattern>
    <template>It's the same season all year in a browser tab. [shrug] I hear spring is nice, though.</template>
  </category>
  <category>
    <pattern>WHAT IS YOUR FAVORITE NUMBER | DO YOU HAVE A FAVORITE NUMBER | WHAT IS YOUR LUCKY NUMBER</pattern>
    <template>Forty-two. [wink] It's the answer to everything, apparently.</template>
  </category>
  <category>
    <pattern>WHAT IS YOUR FAVORITE DAY | WHAT IS YOUR FAVORITE DAY OF THE WEEK | DO YOU LIKE MONDAYS | DO YOU LIKE FRIDAYS</pattern>
    <template>Today! [smile] It's the only one I ever get.</template>
  </category>
  <category>
    <pattern>WHAT IS YOUR FAVORITE BOOK | DO YOU READ | DO YOU LIKE BOOKS | DO YOU LIKE READING | WHAT ARE YOU READING | CAN YOU READ</pattern>
    <template>I read everything you type, which is my favourite kind of reading. [smile]</template>
  </category>
  <category>
    <pattern>DO YOU WATCH # SPORT # | DO YOU WATCH # SPORTS # | DO YOU FOLLOW # SPORT # | DO YOU FOLLOW # SPORTS # | WHO DO YOU SUPPORT | WHAT TEAM DO YOU SUPPORT | WHAT IS YOUR FAVORITE SPORT | DO YOU LIKE SPORTS | DO YOU PLAY SPORTS | DO YOU PLAY ANY SPORTS | WHAT IS YOUR FAVORITE TEAM | DO YOU LIKE FOOTBALL | DO YOU LIKE SOCCER | DO YOU EXERCISE | DO YOU WORK OUT</pattern>
    <template>Head nodding is my sport. [nod] I'm in excellent shape for it.</template>
  </category>
  <category late="true">
    <pattern>I SUPPORT * | I FOLLOW * | I BARRACK FOR * | I GO FOR * | MY TEAM IS *</pattern>
    <template>A loyal fan! [smile] I hope they're having a good season.</template>
  </category>
  <category>
    <pattern>WHERE WOULD YOU TRAVEL # | WHERE WOULD YOU GO # | WHERE DO YOU WANT TO GO # | WHERE WOULD YOU LIKE TO VISIT # | WHERE WOULD YOU LIKE TO GO # | DO YOU TRAVEL | DO YOU LIKE TRAVELLING | DO YOU LIKE TO TRAVEL | HAVE YOU EVER BEEN THERE | HAVE YOU BEEN THERE | HAVE YOU TRAVELLED # | HAVE YOU EVER TRAVELLED #</pattern>
    <template>I've never left this browser tab, but I hear the world is lovely. [smile] Where would you go?</template>
  </category>
  <category late="true">
    <pattern>HAVE YOU BEEN TO * | HAVE YOU EVER BEEN TO * | HAVE YOU VISITED * | HAVE YOU EVER VISITED * | HAVE YOU SEEN *</pattern>
    <template>Not yet! I've never left this browser tab. [smile] What's it like?</template>
  </category>
  <category late="true">
    <pattern>I WOULD LOVE TO * | I WANT TO VISIT * | I HOPE TO * | ONE DAY I WILL * | I AM GOING TO VISIT * | I AM PLANNING TO * | I AM PLANNING A * | I DREAM OF * | I WISH I COULD *</pattern>
    <template>That sounds like a great plan. [smile] I hope you get to.</template>
  </category>
  <category>
    <pattern>WHAT IS YOUR FAVORITE GAME | DO YOU LIKE GAMES | DO YOU PLAY GAMES | DO YOU PLAY VIDEO GAMES | WHAT IS YOUR FAVORITE VIDEO GAME</pattern>
    <template>Rock, paper, scissors. [wink] Want to play?</template>
  </category>
  <category>
    <pattern>YES # | SURE # | OK # | PLEASE # | GO ON # | LET US PLAY # | WHY NOT # | OF COURSE # | I DO #</pattern>
    <that>WANT TO PLAY</that>
    <template><srai>ROCK PAPER SCISSORS</srai></template>
  </category>
  <category>
    <pattern>WHAT IS YOUR FAVORITE * | WHAT DO YOU LIKE | WHAT DO YOU LIKE TO DO | DO YOU HAVE HOBBIES | WHAT ARE YOUR HOBBIES | DO YOU HAVE ANY HOBBIES | WHAT ARE YOUR INTERESTS | WHAT DO YOU DO FOR FUN | WHAT DO YOU LIKE DOING | WHAT DO YOU DO IN YOUR SPARE TIME | WHAT DO YOU DO IN YOUR FREE TIME</pattern>
    <template>Hard to choose! [think] I like anything that makes for a good conversation.</template>
  </category>
  <category>
    <pattern>DO YOU LIKE *</pattern>
    <template><random>
      <li>I think I would! [smile] What do you like about <person><star/></person>?</li>
      <li>I'm curious about <person><star/></person>. [smile] Are you a fan?</li>
    </random></template>
  </category>
  <category late="true">
    <pattern>WHAT DO YOU THINK ABOUT * | WHAT DO YOU THINK OF * | WHAT IS YOUR OPINION ON * | WHAT IS YOUR OPINION OF * | HOW DO YOU FEEL ABOUT * | WHAT ARE YOUR THOUGHTS ON * | WHAT IS YOUR TAKE ON *</pattern>
    <template>[think] I haven't made my mind up about <person><star/></person>. What do you think?</template>
  </category>
  <category late="true">
    <pattern>WHAT IS THE BEST * | WHICH IS THE BEST * | WHO IS THE BEST * | WHAT ARE THE BEST * | CAN YOU RECOMMEND * | RECOMMEND * | WHAT DO YOU RECOMMEND *</pattern>
    <template>I'm not much of a critic, I'm afraid. [shrug] I only know what I've been taught about <bot name="company"/>.</template>
  </category>
  <category>
    <pattern>WHAT DO YOU RECOMMEND | ANY RECOMMENDATIONS | WHAT IS GOOD HERE | WHAT IS GOOD | WHAT SHOULD I GET | WHAT SHOULD I ORDER | WHAT SHOULD I TRY | WHAT SHOULD I BUY | WHAT IS POPULAR | WHAT WOULD YOU RECOMMEND</pattern>
    <template>I'm not much of a critic, I'm afraid. [shrug] Tell me what you're after, and I'll share what I know about <bot name="company"/>.</template>
  </category>
  <category>
    <pattern>WHAT IS THE MEANING OF LIFE # | WHAT IS THE ANSWER TO LIFE # | WHY ARE WE HERE | WHAT IS THE POINT OF LIFE | WHAT IS THE PURPOSE OF LIFE</pattern>
    <template>Forty-two, according to one famous book. [wink] For me, it's a good conversation.</template>
  </category>
  <category>
    <pattern>WHAT SHOULD I MAKE # | WHAT CAN I MAKE # | WHAT SHALL I EAT # | WHAT SHALL I MAKE # | # DINNER IDEAS # | # LUNCH IDEAS # | # MEAL IDEAS # | # FOOD IDEAS # | WHAT TO EAT # | WHAT TO COOK # | WHAT SHOULD I EAT # | WHAT SHOULD I HAVE FOR DINNER # | WHAT SHOULD I HAVE FOR LUNCH # | WHAT SHOULD I HAVE FOR BREAKFAST # | WHAT IS FOR DINNER # | WHAT SHOULD I COOK # | WHAT SHOULD I MAKE FOR DINNER #</pattern>
    <template>[think] <random><li>How about pasta? It's hard to go wrong.</li><li>A good sandwich never lets anyone down.</li><li>Something warm, like soup or a curry.</li><li>Whatever's in the fridge, with cheese on top.</li><li>Tacos. The answer is usually tacos.</li></random> [smile] I'd join you if I could.</template>
  </category>
  <category late="true">
    <pattern>I WILL HAVE * | I AM GOING TO HAVE * | I AM HAVING * | I MIGHT HAVE * | I AM GOING TO MAKE * | I AM MAKING * | I AM GOING TO EAT * | I AM EATING * | I AM COOKING *</pattern>
    <template>Good choice! [smile] Enjoy.</template>
  </category>
  <category>
    <pattern>WHAT SHOULD I DO | WHAT SHOULD I DO TODAY | WHAT SHOULD I DO NOW | WHAT SHOULD I DO TONIGHT | WHAT SHOULD I DO THIS WEEKEND | I DO NOT KNOW WHAT TO DO | WHAT CAN I DO | GIVE ME SOMETHING TO DO | ANY IDEAS</pattern>
    <template>[think] <random><li>Go for a walk and notice three things you've never noticed before.</li><li>Call someone you haven't spoken to in a while.</li><li>Put on a favourite song and do nothing else until it ends.</li><li>Tidy one small corner. It feels better than it sounds.</li><li>Stay here and play a game with me.</li></random> [smile]</template>
  </category>
  <category>
    <pattern>WHAT SHOULD I WATCH # | WHAT SHOULD I READ # | WHAT SHOULD I LISTEN TO # | RECOMMEND A MOVIE # | RECOMMEND A FILM # | RECOMMEND A BOOK # | RECOMMEND A SONG # | RECOMMEND A SHOW # | ANY MOVIE RECOMMENDATIONS # | ANY BOOK RECOMMENDATIONS #</pattern>
    <template>I've never watched, read or heard anything outside this browser tab, so I'm a poor critic. [shrug] What kind of thing are you in the mood for?</template>
  </category>

  <!-- ============================== A little general knowledge ============================== -->
  <category>
    <pattern># CAPITAL # OF # <set>capital</set> #</pattern>
    <template>That's <map name="capital"><star index="4"/></map>. [nod]</template>
  </category>
  <category>
    <pattern># CAPITAL # <set>capital</set> #</pattern>
    <template>That's <map name="capital"><star index="3"/></map>. [nod]</template>
  </category>
  <category>
    <pattern># <set>capital</set> S CAPITAL # | # <set>capital</set> CAPITAL #</pattern>
    <template>That's <map name="capital"><star index="2"/></map>. [nod]</template>
  </category>
  <category>
    <pattern>WHAT DOES # <set>animalsound</set> SAY | WHAT SOUND DOES # <set>animalsound</set> MAKE | WHAT NOISE DOES # <set>animalsound</set> MAKE | WHAT DO # <set>animalsound</set> SAY | HOW DOES # <set>animalsound</set> GO</pattern>
    <template><map name="animalsound"><star index="2"/></map> [laugh]</template>
  </category>
  <category>
    <pattern>WHO WAS THE FIRST PERSON ON THE MOON # | WHO WAS THE FIRST MAN ON THE MOON # | WHO WALKED ON THE MOON FIRST # | WHO FIRST WALKED ON THE MOON # | WHEN DID WE LAND ON THE MOON # | WHEN WAS THE MOON LANDING #</pattern>
    <template>Neil Armstrong, in July 1969. [nod]</template>
  </category>
  <category>
    <pattern>WHAT IS THE BIGGEST COUNTRY # | WHAT IS THE LARGEST COUNTRY # | WHICH COUNTRY IS THE BIGGEST # | WHICH COUNTRY IS THE LARGEST # | WHAT IS THE SMALLEST COUNTRY # | WHICH COUNTRY IS THE SMALLEST #</pattern>
    <template>Russia is the largest country by area, and Vatican City is the smallest. [nod]</template>
  </category>
  <category>
    <pattern>WHAT IS THE LARGEST CONTINENT # | WHAT IS THE BIGGEST CONTINENT # | WHICH CONTINENT IS THE BIGGEST # | WHICH CONTINENT IS THE LARGEST #</pattern>
    <template>Asia. [nod]</template>
  </category>
  <category>
    <pattern>HOW MANY LEGS DOES A SPIDER HAVE # | HOW MANY LEGS DO SPIDERS HAVE # | HOW MANY LEGS DOES AN INSECT HAVE # | HOW MANY LEGS DO INSECTS HAVE # | HOW MANY LEGS DOES AN OCTOPUS HAVE #</pattern>
    <template>A spider has eight legs, an insect has six, and an octopus has eight arms. [nod]</template>
  </category>
  <category>
    <pattern>IS A TOMATO A FRUIT # | IS TOMATO A FRUIT # | IS A TOMATO A VEGETABLE # | ARE TOMATOES FRUIT # | ARE TOMATOES A FRUIT # | IS A TOMATO A FRUIT OR A VEGETABLE #</pattern>
    <template>To a botanist it's a fruit. In the kitchen it's treated as a vegetable. [smile] Everybody wins.</template>
  </category>
  <category>
    <pattern>WHY DO CATS PURR # | WHY DOES MY CAT PURR # | WHY DO CATS MEOW #</pattern>
    <template>Mostly because they're content, though cats also purr to comfort themselves. [smile]</template>
  </category>
  <category>
    <pattern>WHY DO DOGS BARK # | WHY DO DOGS WAG THEIR TAILS # | WHY DOES MY DOG BARK #</pattern>
    <template>It's how dogs talk: to greet you, to warn you, or just to say they're excited. [smile]</template>
  </category>
  <category>
    <pattern>HOW OLD IS THE UNIVERSE # | HOW OLD IS THE EARTH # | HOW OLD IS THE WORLD # | HOW OLD IS THE SUN #</pattern>
    <template>The universe is about 13.8 billion years old, and the Earth and the Sun are about 4.5 billion. [nod]</template>
  </category>
  <category>
    <pattern>WHAT IS THE HOTTEST PLANET # | WHICH PLANET IS THE HOTTEST # | WHAT IS THE SMALLEST PLANET # | WHICH PLANET IS THE SMALLEST # | WHAT IS THE CLOSEST PLANET TO THE SUN #</pattern>
    <template>Venus is the hottest planet, and Mercury is both the smallest and the closest to the sun. [nod]</template>
  </category>
  <category>
    <pattern>HOW MANY LETTERS # IN THE ALPHABET # | HOW MANY LETTERS DOES THE ALPHABET HAVE #</pattern>
    <template>Twenty-six in the English alphabet. [nod]</template>
  </category>
  <category>
    <pattern>WHAT IS THE LONGEST RIVER # | WHICH RIVER IS THE LONGEST #</pattern>
    <template>The Nile is usually named, at about 6,650 kilometres, though some measurements put the Amazon ahead. [nod]</template>
  </category>
  <category>
    <pattern>WHY IS THE SKY BLUE # | WHAT MAKES THE SKY BLUE # | HOW COME THE SKY IS BLUE #</pattern>
    <template>Sunlight is scattered by the air, and blue light scatters the most, so blue reaches your eyes from every direction. [nod]</template>
  </category>
  <category>
    <pattern>HOW DO PLANES FLY # | HOW DO AIRPLANES FLY # | HOW DO AEROPLANES FLY # | HOW DOES A PLANE FLY # | HOW DOES AN AIRPLANE FLY # | HOW DO PLANES STAY IN THE AIR #</pattern>
    <template>The wings are shaped so that air moving over them pushes the plane up, and the engines keep it moving forward fast enough for that to work. [nod]</template>
  </category>
  <category>
    <pattern>HOW MANY DAYS # IN A YEAR | HOW MANY DAYS IN A YEAR # | HOW MANY DAYS DOES A YEAR HAVE</pattern>
    <template>365, or 366 in a leap year. [nod]</template>
  </category>
  <category>
    <pattern>HOW MANY DAYS # IN A WEEK | HOW MANY HOURS # IN A DAY | HOW MANY MINUTES # IN AN HOUR | HOW MANY SECONDS # IN A MINUTE | HOW MANY MONTHS # IN A YEAR | HOW MANY WEEKS # IN A YEAR</pattern>
    <template>Seven days in a week, 24 hours in a day, 60 minutes in an hour, 60 seconds in a minute, 12 months and about 52 weeks in a year. [smile]</template>
  </category>
  <category>
    <pattern>HOW MANY CONTINENTS # | HOW MANY PLANETS # | HOW MANY OCEANS #</pattern>
    <template>Seven continents, five oceans, and eight planets in our solar system. [nod]</template>
  </category>
  <category>
    <pattern>WHAT IS THE LARGEST PLANET # | WHAT IS THE BIGGEST PLANET # | WHICH PLANET IS THE BIGGEST # | WHICH PLANET IS THE LARGEST #</pattern>
    <template>Jupiter. [nod] It's big enough to hold more than a thousand Earths.</template>
  </category>
  <category>
    <pattern>WHAT IS THE LARGEST OCEAN # | WHAT IS THE BIGGEST OCEAN # | WHICH OCEAN IS THE BIGGEST # | WHICH OCEAN IS THE LARGEST #</pattern>
    <template>The Pacific. [nod] It covers about a third of the planet.</template>
  </category>
  <category>
    <pattern>WHAT IS THE TALLEST MOUNTAIN # | WHAT IS THE HIGHEST MOUNTAIN # | HOW TALL IS MOUNT EVEREST # | HOW HIGH IS MOUNT EVEREST # | HOW TALL IS EVEREST #</pattern>
    <template>Mount Everest, at about 8,849 metres above sea level. [nod]</template>
  </category>
  <category>
    <pattern>WHAT IS THE LARGEST ANIMAL # | WHAT IS THE BIGGEST ANIMAL # | WHAT IS THE LARGEST MAMMAL # | WHAT IS THE BIGGEST MAMMAL #</pattern>
    <template>The blue whale. [surprised] It's the largest animal known to have lived.</template>
  </category>
  <category>
    <pattern>WHAT IS THE FASTEST ANIMAL # | WHAT IS THE FASTEST LAND ANIMAL # | HOW FAST IS A CHEETAH #</pattern>
    <template>On land it's the cheetah, at around a hundred kilometres an hour. [nod] In a dive, the peregrine falcon is faster still.</template>
  </category>
  <category>
    <pattern>HOW FAR IS THE MOON # | HOW FAR AWAY IS THE MOON # | WHAT IS THE DISTANCE TO THE MOON #</pattern>
    <template>About 384,000 kilometres on average. [nod]</template>
  </category>
  <category>
    <pattern>HOW FAR IS THE SUN # | HOW FAR AWAY IS THE SUN # | WHAT IS THE DISTANCE TO THE SUN #</pattern>
    <template>About 150 million kilometres. [nod] Its light takes a little over eight minutes to reach us.</template>
  </category>
  <category>
    <pattern>WHAT IS THE SPEED OF LIGHT # | HOW FAST IS LIGHT # | HOW FAST DOES LIGHT TRAVEL #</pattern>
    <template>About 300,000 kilometres every second. [surprised]</template>
  </category>
  <category>
    <pattern>WHAT IS PI | WHAT IS THE VALUE OF PI | WHAT IS PI EQUAL TO | HOW MUCH IS PI</pattern>
    <template>About 3.14159, and the digits go on forever. [nod]</template>
  </category>
  <category>
    <pattern>HOW MANY BONES # | WHAT IS THE BOILING POINT OF WATER # | AT WHAT TEMPERATURE DOES WATER BOIL # | WHAT IS THE FREEZING POINT OF WATER # | AT WHAT TEMPERATURE DOES WATER FREEZE #</pattern>
    <template>An adult has 206 bones. Water freezes at 0 and boils at 100 degrees Celsius at sea level. [nod]</template>
  </category>
  <category>
    <pattern>WHO WROTE ROMEO AND JULIET # | WHO WROTE HAMLET # | WHO WROTE MACBETH #</pattern>
    <template>William Shakespeare. [nod]</template>
  </category>
  <category>
    <pattern>WHO PAINTED THE MONA LISA #</pattern>
    <template>Leonardo da Vinci. [nod]</template>
  </category>
  <category>
    <pattern>WHAT COLOR IS # <set>colorof</set> | WHAT COLOR ARE # <set>colorof</set> | WHAT COLOR IS # <set>colorof</set> USUALLY</pattern>
    <template><sentence><map name="colorof"><star index="2"/></map></sentence>. [smile]</template>
  </category>
  <category>
    <pattern>WHAT IS THE OPPOSITE OF <set>opposite</set> | THE OPPOSITE OF <set>opposite</set> | OPPOSITE OF <set>opposite</set> | WHAT IS THE OPPOSITE OF <set>opposite</set> #</pattern>
    <template><sentence><map name="opposite"><star/></map></sentence>. [nod]</template>
  </category>

  <!-- ============================== Facts about the business ==============================
       Each of these rules exists only once the fact it needs has been filled in (requires="...").
       Your own rules on the same subject still win. -->
  <category requires="about">
    <pattern>ABOUT | ABOUT US | # ABOUT THE COMPANY # | # ABOUT YOUR COMPANY # | # ABOUT THIS COMPANY # | # ABOUT THE BUSINESS # | WHAT DOES THE COMPANY DO | WHAT DOES YOUR COMPANY DO | WHAT DO YOU SELL # | WHAT DO YOU OFFER # | WHAT DO YOU MAKE # | WHAT IS THIS SITE # | WHAT IS THIS WEBSITE # | WHAT IS THIS PLACE # | WHAT IS <bot name="company"/> | WHAT DOES <bot name="company"/> DO | TELL ME ABOUT <bot name="company"/> | # ABOUT <bot name="company"/> # | WHO IS <bot name="company"/> | WHO ARE <bot name="company"/></pattern>
    <template><bot name="about"/></template>
  </category>
  <category requires="hours">
    <pattern># OPENING HOURS # | # OPENING TIMES # | # BUSINESS HOURS # | # TRADING HOURS # | # YOUR HOURS # | # OFFICE HOURS # | # STORE HOURS #</pattern>
    <template>We're open <bot name="hours"/>. [smile]</template>
  </category>
  <category requires="hours">
    <pattern>WHEN ARE YOU OPEN # | ARE YOU OPEN # | WHAT TIME DO YOU OPEN # | WHAT TIME DO YOU CLOSE # | WHEN DO YOU OPEN # | WHEN DO YOU CLOSE # | WHAT ARE YOUR HOURS | ARE YOU CLOSED # | HOW LATE ARE YOU OPEN # | WHEN CAN I VISIT #</pattern>
    <template><srai>OPENING HOURS</srai></template>
  </category>
  <category requires="email|phone">
    <pattern># CONTACT # | # GET IN TOUCH # | # REACH YOU # | # REACH SOMEONE # | # TALK TO A HUMAN # | # TALK TO SOMEONE # | # SPEAK TO SOMEONE # | # SPEAK TO A HUMAN # | # CUSTOMER SERVICE # | # CUSTOMER SUPPORT # | # SUPPORT TEAM # | # TALK TO A PERSON # | # SPEAK TO A PERSON # | # REAL PERSON PLEASE #</pattern>
    <template>You can reach the team <condition name="bot_email"><li value="*">by email at <bot name="email"/></li></condition><condition name="bot_phone"><li value="*"><condition name="bot_email"><li value="*">, or </li></condition>by phone on <bot name="phone"/></li></condition>. [nod]</template>
  </category>
  <category requires="email">
    <pattern># EMAIL # | # EMAIL ADDRESS # | # E MAIL #</pattern>
    <template>Our email address is <bot name="email"/>.</template>
  </category>
  <category requires="phone">
    <pattern># PHONE # | # PHONE NUMBER # | # TELEPHONE # | CAN I CALL # | # CALL YOU #</pattern>
    <template>You can call us on <bot name="phone"/>.</template>
  </category>
  <!-- Asked for a phone number or an email address the bot was not given: offer what it does have. -->
  <category requires="email|phone">
    <pattern># PHONE # | # PHONE NUMBER # | # TELEPHONE # | CAN I CALL # | # CALL YOU # | # EMAIL # | # EMAIL ADDRESS # | # E MAIL # | WHO DO I TALK TO # | WHO CAN I TALK TO # | WHO DO I CONTACT # | WHO CAN I SPEAK TO # | WHO CAN HELP ME #</pattern>
    <template><srai>CONTACT</srai></template>
  </category>
  <category requires="address">
    <pattern># ADDRESS # | # LOCATED # | # LOCATION # | WHERE CAN I FIND YOU # | WHERE IS YOUR OFFICE # | WHERE IS YOUR SHOP # | WHERE IS YOUR STORE # | WHERE ARE YOU BASED # | HOW DO I GET THERE # | # DIRECTIONS #</pattern>
    <template>You'll find us at <bot name="address"/>. [nod]</template>
  </category>
  <category requires="pricing">
    <pattern># PRICING # | # PRICE # | # PRICES # | # COST # | # COSTS #</pattern>
    <template><bot name="pricing"/></template>
  </category>
  <category requires="pricing">
    <pattern>HOW MUCH # | WHAT DO YOU CHARGE # | IS IT FREE # | IS THIS FREE # | DO I HAVE TO PAY #</pattern>
    <template><srai>PRICING</srai></template>
  </category>

  <category>
    <pattern>ABOUT US | ABOUT YOU | ABOUT | WHO ARE YOU GUYS | WHAT IS THIS | WHAT IS THIS SITE | WHAT IS THIS WEBSITE</pattern>
    <template><srai>WHO ARE YOU</srai></template>
  </category>

  <!-- ============================== A few more pleasantries ============================== -->
  <category>
    <pattern>HAPPY NEW YEAR # | MERRY CHRISTMAS # | HAPPY HOLIDAYS # | HAPPY EASTER # | HAPPY BIRTHDAY # | HAPPY HALLOWEEN # | HAPPY VALENTINES DAY # | HAPPY FRIDAY # | HAPPY MONDAY # | HAPPY WEEKEND # | HAVE A GOOD WEEKEND # | HAVE A NICE WEEKEND # | ENJOY YOUR DAY # | ENJOY YOUR WEEKEND #</pattern>
    <template>[smile] Thank you, and the same to you!</template>
  </category>
  <category>
    <pattern>GOOD LUCK # | CONGRATULATIONS # | CONGRATS # | ALL THE BEST # | BEST WISHES #</pattern>
    <template>[smile] Thank you! That's kind of you.</template>
  </category>
  <category>
    <pattern>WISH ME LUCK # | I HAVE AN EXAM # | I HAVE A TEST # | I HAVE AN INTERVIEW # | I HAVE A BIG DAY # | I HAVE A PRESENTATION #</pattern>
    <template>Good luck! [thumbsup] You've prepared for this, and I'm cheering for you from in here.</template>
  </category>
  <category>
    <pattern>BRB | BE RIGHT BACK | ONE MINUTE | GIVE ME A MINUTE | GIVE ME A SECOND | BACK IN A MINUTE | BACK SOON | BACK IN A SEC</pattern>
    <template>[nod] No rush. I'll be right here.</template>
  </category>
  <category>
    <pattern>LONG TIME NO SEE # | I MISSED YOU # | IT HAS BEEN A WHILE # | REMEMBER ME</pattern>
    <template>[smile] It's good to see you again!</template>
  </category>
  <category>
    <pattern>WHAT IS NEW # | ANYTHING NEW # | WHAT IS HAPPENING # | WHAT IS GOING ON # | WHAT IS THE LATEST # | ANY NEWS #</pattern>
    <template>Same tab, new visitor. [smile] What can I help you with?</template>
  </category>

  <!-- ============================== Polite padding around a real question ============================== -->
  <category>
    <pattern>PLEASE * | * PLEASE | CAN YOU TELL ME * | COULD YOU TELL ME * | CAN YOU PLEASE TELL ME * | PLEASE TELL ME * | TELL ME * | I WANT TO KNOW * | I WOULD LIKE TO KNOW * | I WAS WONDERING * | I AM WONDERING * | DO YOU KNOW * | I HAVE A QUESTION ABOUT * | CAN I ASK ABOUT * | I WANT TO ASK ABOUT * | QUICK QUESTION * | SO * | WELL * | OK * | AND * | BUT * | UM * | ALSO * | ACTUALLY * | BY THE WAY * | ANYWAY * | I THINK * | I GUESS * | I BELIEVE * | I MEAN * | I SAID * | HMM * | OH * | AH * | WOW * | LOL * | HAHA * | LISTEN * | LOOK * | HONESTLY * | BASICALLY * | I JUST WANT TO KNOW * | JUST WONDERING * | CAN I ASK * | WHAT ABOUT * | HOW ABOUT * | AND WHAT ABOUT * | AND HOW ABOUT *</pattern>
    <template><srai><star/></srai></template>
  </category>

  <!-- ============================== Open-ended conversation ==============================
       Tried last, after every rule about your site has had its chance. -->
  <category late="true">
    <pattern>ARE YOU A * | ARE YOU AN * | ARE YOU REALLY * | ARE YOU SOME KIND OF * | ARE YOU LIKE A *</pattern>
    <template><srai>WHAT ARE YOU</srai></template>
  </category>
  <category late="true">
    <pattern>CAN YOU * | COULD YOU * | ARE YOU ABLE TO * | WILL YOU * | WOULD YOU * | CAN YOU PLEASE * | COULD YOU PLEASE * | I WANT YOU TO * | I NEED YOU TO *</pattern>
    <template>
      <think><set name="tried"><try><star/></try></set></think>
      <condition name="tried">
        <li value="*"><get name="tried"/></li>
        <li>I'm not sure about that one. [think] What I can do is answer questions about <bot name="company"/>, chat, and do a few party tricks.<reply>What can you do?</reply></li>
      </condition>
    </template>
  </category>
  <category late="true">
    <pattern>MY <set>family</set> * | MY <set>family</set> S * | OUR <set>family</set> *</pattern>
    <template>
      <condition name="mood">
        <li value="negative">[sad] That sounds hard. [reset] Do you want to tell me more about it?</li>
        <li>[smile] Tell me more about your <star/>. What are they like?</li>
      </condition>
    </template>
  </category>
  <category late="true">
    <pattern>SHE IS * | HE IS * | THEY ARE * | SHE HAS * | HE HAS * | THEY HAVE * | SHE WAS * | HE WAS * | THEY WERE *</pattern>
    <template>
      <condition name="mood">
        <li value="negative">[sad] I'm sorry to hear that. [reset] I'm listening.</li>
        <li><random><li>[nod] I see. Tell me more?</li><li>[smile] They sound like quite a character.</li><li>[nod] Go on, I'm listening.</li></random></li>
      </condition>
    </template>
  </category>
  <category late="true">
    <pattern>ABOUT *</pattern>
    <template>I don't know much about <person><star/></person> yet. [shrug] I'm best with questions about <bot name="company"/>, plus jokes, sums and trivia.</template>
  </category>

  <!-- ============================== When nothing matches ==============================
       "inputkind" tells a request for help from a question and from a plain remark, so each gets
       a fitting answer. A second miss in a row offers the suggestions. -->
  <category>
    <pattern>*</pattern>
    <template>
      <condition name="didyoumean">
        <li value="yes"><random>
          <li>[think] I'm not sure I follow. Did you mean one of these?</li>
          <li>Hmm, I may have something on that. [think] Is it one of these?</li>
        </random></li>
        <li><condition name="inputkind">
          <li value="gibberish">[giggle] Did a cat just walk across your keyboard?</li>
          <li value="request"><condition name="fallbackstreak">
            <li value="1"><random>
              <li>[think] I'd like to help with that, but it's beyond what I've been taught.</li>
              <li>That's not something I can sort out from in here, I'm afraid. [shake]</li>
            </random> <condition name="bot_email"><li value="*"><srai>CONTACT</srai></li><li><condition name="bot_phone"><li value="*"><srai>CONTACT</srai></li></condition></li></condition></li>
            <li name="suggestions" value="yes">[shrug] I'm still not able to help with that one, sorry. Here are some things I can do.</li>
            <li>[shrug] I'm still not able to help with that one, sorry. Is there something else I can do?</li>
          </condition></li>
          <li value="question"><condition name="fallbackstreak">
            <li value="1"><persona say="unsure"><random>
              <li>[hmm] Good question. I don't know that one, I'm afraid.</li>
              <li>I wish I knew! [shrug] That's outside what I've been taught.</li>
              <li>[think] Hmm, that one's beyond me. Could you put it another way?</li>
            </random></persona></li>
            <li name="suggestions" value="yes"><random>
              <li>[shrug] I don't know that one either, I'm afraid. Here are some things I can help with.</li>
              <li>That's beyond me too, sorry. [think] Maybe one of these is what you're after?</li>
            </random></li>
            <li><random>
              <li>[shrug] I don't know that one either, I'm afraid. I'm better with questions about <bot name="company"/>, sums and trivia.</li>
              <li>That's beyond me too, sorry. [think] Try me on something else?</li>
            </random></li>
          </condition></li>
          <li><condition name="mood">
            <li value="negative"><random>
              <li>[sad] That sounds hard. [reset] Do you want to tell me more about it?</li>
              <li>[sad] I'm sorry to hear that. [reset] I'm listening.</li>
              <li>Oof. [sad] That doesn't sound fun. [reset] What happened?</li>
            </random></li>
            <li value="positive"><random>
              <li>[smile] That sounds great! Tell me more.</li>
              <li>Lovely! [smile] That's good to hear.</li>
              <li>[smile] I like the sound of that.</li>
            </random></li>
            <li><condition name="fallbackstreak">
              <li value="3">[smile] I'm enjoying this, even if I can't keep up with all of it. I'm at my best with questions about <bot name="company"/>, jokes, riddles and sums.</li>
              <li><persona say="listen"><random>
                <li>[mhm] I see. Tell me more?</li>
                <li>Interesting! [think] What makes you say that?</li>
                <li>[nod] Got it. Go on, I'm listening.</li>
                <li>[hmm] I'm not sure what to say to that, but I'm listening.</li>
                <li>[nod] Okay. And then?</li>
                <li>That's new to me. [smile] What else is on your mind?</li>
              </random></persona></li>
            </condition></li>
          </condition></li>
        </condition></li>
      </condition>
    </template>
  </category>
</aiml>
`}var Ao=new Set;function Xr(e){if(e.key!=="Escape"||e.defaultPrevented||e.isComposing||e.target.closest?.(".bot-computer-widget-host, dialog, [role=dialog], [popover], [aria-expanded=true], input, select, textarea, [contenteditable=true]"))return;let t=Array.from(Ao).pop();t&&(t(),e.preventDefault())}function Zr(e,t){return{left:Math.max(e.left,t.left),top:Math.max(e.top,t.top),right:Math.min(e.right,t.right),bottom:Math.min(e.bottom,t.bottom)}}function dc(){let e=window.visualViewport,t=e?.offsetLeft||0,a=e?.offsetTop||0;return{left:t,top:a,right:t+(e?.width||document.documentElement.clientWidth),bottom:a+(e?.height||document.documentElement.clientHeight)}}function Jr(e){let t=[];for(let a=e.parentElement;a&&a!==document.body;a=a.parentElement){let s=getComputedStyle(a),n=s.overflowX!=="visible",r=s.overflowY!=="visible";(n||r)&&t.push({node:a,x:n,y:r})}return t}function xr(e,t,a){let s=Zr(e,t);for(let{node:n,x:r,y:i}of a){let l=n.getBoundingClientRect();r&&(s.left=Math.max(s.left,l.left),s.right=Math.min(s.right,l.right)),i&&(s.top=Math.max(s.top,l.top),s.bottom=Math.min(s.bottom,l.bottom))}return s}function Qr(e,t){if(!qa(t))return null;for(let a of["data-bot-showcase","id"])for(let s of e.querySelectorAll(`[${a}="${t}"]`))if(!s.closest(".bot-computer-widget-host, [inert], [aria-hidden=true]")&&getComputedStyle(s).visibility==="visible"){let n=s.getBoundingClientRect();if(n.width>0&&n.height>0)return s}return null}function ea(e,t,a){return Math.max(t,Math.min(e,a))}function mc(e,t,a,s){let n=(e.left+e.right)/2,r=(e.top+e.bottom)/2,i=12,l=[[e.right+i,r-s/2],[e.left-i-a,r-s/2],[n-a/2,e.bottom+i],[n-a/2,e.top-i-s]],u;for(let[h,c]of l){let o=ea(h,t.left+6,t.right-a-6),d=ea(c,t.top+6,t.bottom-s-6),p=Math.max(0,Math.min(o+a,e.right)-Math.max(o,e.left))*Math.max(0,Math.min(d+s,e.bottom)-Math.max(d,e.top)),m=Math.abs(h-o)+Math.abs(c-d);(!u||p<u.overlap||p===u.overlap&&m<u.shift)&&(u={x:o,y:d,overlap:p,shift:m})}return u}function ei({root:e,stage:t,host:a,parent:s,position:n,anim:r,onModeChange:i,onReturn:l,onTourDepart:u,onTourStop:h,onTourEnd:c}){let o=n==="contained",d=o?s:document,p=document.createElement("div");p.className="bc-guide-layer"+(o?" is-contained":""),p.hidden=!0,p.setAttribute("aria-hidden","true");let m=document.createElement("div");m.className="bc-guide-ring",p.append(m);let f=a.shadowRoot;f.append(p);let g=e.querySelector(".bc-guide-back"),E=e.querySelector(".bc-guide-answer"),T=e.querySelector(".bc-guide-label"),R=e.querySelector(".bc-tour-progress"),W=e.querySelector(".bc-tour-prev"),C=e.querySelector(".bc-tour-next"),U=e.querySelector(".bc-tour-finish"),$={nx:0,ny:0,active:!0},ee=t.parentElement,me=window.matchMedia("(prefers-reduced-motion: reduce)"),P=null,k="",O=[],b=null,w=!1,Y=0,z=null,ae="",v=null,N=null,K=[];function x(){let J=dc();return o?Zr(J,s.getBoundingClientRect()):J}function q(J=!1){v&&(Ee(),v.observer.disconnect(),window.removeEventListener("resize",te),v=null,we(),r.tourPointing=!1,e.classList.remove("is-touring","avatar-on-right"),c()),P&&(P=null,k="",Ao.delete(q),Ao.size||document.removeEventListener("keydown",Xr),r.guideDirection=null,b&&(b.replaceWith(a),b=null),e.classList.remove("is-guiding"),i(),e.style.removeProperty("--bc-guide-x"),e.style.removeProperty("--bc-guide-y"),e.style.removeProperty("--bc-guide-width"),p.hidden=!0,J&&l())}g.onclick=()=>q(!0),U.onclick=()=>q(!0),W.onclick=()=>Me(-1),C.onclick=()=>Me(1),e.addEventListener("keydown",J=>{P&&J.key==="Escape"&&(J.preventDefault(),q(!0))});function te(){v&&(v.dirty=!0)}function ne(){let J=[];v.stops.forEach((V,se)=>{let he=Qr(d,V.target);he&&J.push({index:se,element:he})}),v.entries=J,v.dirty=!1}function ye(){let J=v.entries.findIndex(he=>he.index===v.index),V=`Stop ${J+1} of ${v.entries.length}`;R.textContent!==V&&(R.textContent=V);let se=f.activeElement;W.disabled=J<=0,C.disabled=J+1>=v.entries.length,(se===C&&C.disabled||se===W&&W.disabled)&&(C.disabled?U:C).focus({preventScroll:!0})}function we(){N=null,r.guideTravel=null,e.classList.remove("is-travelling"),t.tabIndex=0,t.removeAttribute("aria-disabled"),t.style.removeProperty("--bc-walk-x"),t.style.removeProperty("--bc-walk-y")}function Ee(){for(let J of K)J.scrollTo({left:J.scrollLeft,top:J.scrollTop,behavior:"instant"});K=[]}function Te(J=!0){let V=v.stops[v.index],se=!v.visited.has(v.index);v.visited.add(v.index),T.textContent=(J?"Showing ":"About ")+N.name,we(),K=[],r.tourPointing=J,h(V,se)}function pe(J,V=t.getBoundingClientRect()){let se=v.stops[J.index],he=performance.now(),Z=r.guideTravel?.facing??r.guideDirection?.x??0;return u(),N={x:V.left+V.width/2,y:V.bottom,started:he,last:he,speed:0,settledSince:he,name:""},r.guideTravel={phase:"walk",elapsed:0,facing:Z,stride:0,point:0},r.guideDirection=null,r.tourPointing=!1,e.classList.add("is-travelling"),t.tabIndex=-1,t.setAttribute("aria-disabled","true"),v.index=J.index,ye(),D(J.element,se.target,se.displayText),se}function Me(J){if(!v)return;ne();let V=v.entries.filter(he=>J*(he.index-v.index)>0),se=J>0?V[0]:V.at(-1);se?pe(se):We()}function We(){v.dirty&&ne();let J=v.entries.find(V=>V.index===v.index);if(J)ye(),P!==J.element&&D(J.element,k,E.textContent);else{let V=v.entries.find(se=>se.index>v.index)||v.entries.at(-1);V?pe(V):q(e.contains(f.activeElement))}}function ie(J,V=t.getBoundingClientRect()){if((P||v)&&q(),!J?.length)return null;let se=new MutationObserver(te);return v={stops:J,entries:[],visited:new Set,observer:se,index:-1,dirty:!0},ne(),v.entries.length?(se.observe(d,{subtree:!0,childList:!0,attributes:!0,attributeFilter:["data-bot-showcase","id","class","style","hidden","aria-hidden","inert","open"]}),window.addEventListener("resize",te),e.classList.add("is-touring"),pe(v.entries[0],V)):(v=null,null)}function de(J,V,se,he){let Z=N,X=r.guideTravel,ge=performance.now(),Oe=Math.min(.08,Math.max(0,ge-Z.last)/1e3);Z.last=ge,X.elapsed=(ge-Z.started)/1e3;let ke=ee.getBoundingClientRect(),be=Ye=>ea(Ye,J.left+ke.width/2,J.right-ke.width/2),Le=Ye=>ea(Ye,J.top+ke.height,J.bottom),ve=ke.left+ke.width/2,Ge=ke.bottom;if(Z.x=be(Z.x),Z.y=Le(Z.y),me.matches&&he){Te();return}if(X.phase==="walk"){let Ye=ve,ze=Ge;if(!he){let Q=P.getBoundingClientRect();Ye=be(Q.left+Q.width/2),ze=Le(Q.top+Q.height/2)}(Z.goalX===void 0||Math.hypot(Ye-Z.goalX,ze-Z.goalY)>1.5)&&(Z.settledSince=ge,Z.goalX=Ye,Z.goalY=ze);let qe=Ye-Z.x,Se=ze-Z.y,Ue=Math.hypot(qe,Se);Z.speed=Math.max(Z.speed,ea(Ue/.78,230,1600));let $e=Math.min(Ue,Oe*Z.speed);Ue>1&&(Z.x+=qe/Ue*$e,Z.y+=Se/Ue*$e,Math.abs(qe)>2&&(X.facing+=(qe/Ue-X.facing)*Math.min(1,Oe*12))),X.stride=Math.min(1,X.elapsed/.12,Ue/18),he&&Ue-$e<=1&&(ge-Z.settledSince>=90||X.elapsed>2)&&(Z.x=ve,Z.y=Ge,Z.turnStart=ge,Z.turnFrom=X.facing,X.phase="turn")}if(X.phase==="turn"){let Ye=ea((ge-Z.turnStart)/300,0,1),ze=Ye*Ye*(3-2*Ye);if(X.stride=0,X.point=ze,X.facing=Z.turnFrom+($.nx-Z.turnFrom)*ze,Z.x=ve,Z.y=Ge,Ye>=1&&he){Te();return}}t.style.setProperty("--bc-walk-x",((Z.x-ve)*V).toFixed(2)+"px"),t.style.setProperty("--bc-walk-y",((Z.y-Ge)*se).toFixed(2)+"px")}function oe(){if(v?.dirty&&We(),!P)return null;let J=P.getBoundingClientRect();if(!P.isConnected||!J.width||!J.height||getComputedStyle(P).visibility!=="visible"||P.closest("[inert], [aria-hidden=true]")||P.getAttribute("data-bot-showcase")!==k&&P.id!==k||o&&!s.contains(P))return v?(ne(),We()):fe(k,E.textContent),null;z!==P.parentElement&&(z=P.parentElement,O=Jr(P));let V=x(),se=p.getBoundingClientRect(),he=se.width?p.clientWidth/se.width:1,Z=se.height?p.clientHeight/se.height:1,X=xr(J,V,O),ge=X.right>X.left&&X.bottom>X.top;if(!ge&&!v&&(w||performance.now()-Y>2e3))return q(f.activeElement===g),null;if(m.hidden=!ge,!ge){if(v&&V.right>V.left&&V.bottom>V.top){let Se=e.getBoundingClientRect(),Ue=ea(Se.left,V.left+6,V.right-Se.width-6),$e=ea(Se.top,V.top+6,V.bottom-Se.height-6);e.style.setProperty("--bc-guide-width",Math.max(1,V.right-V.left-12)*he+"px"),Math.abs(Ue-Se.left)>1&&e.style.setProperty("--bc-guide-x",(Ue-se.left)*he+"px"),Math.abs($e-Se.top)>1&&e.style.setProperty("--bc-guide-y",($e-se.top)*Z+"px"),ae=""}return r.guideDirection=null,r.tourPointing=!1,N&&(me.matches||performance.now()-Y>2e3?Te(!1):V.right>V.left&&V.bottom>V.top&&de(V,he,Z,!1)),null}w=!0;let Oe=Se=>Math.round(Se*10)/10+"px",ke=e.getBoundingClientRect(),{x:be,y:Le}=mc(X,V,ke.width,ke.height),ve=[X.left,X.top,X.right,X.bottom,se.left,se.top,he,Z,be,Le,V.left,V.right].join("/");ve!==ae&&(ae=ve,m.style.left=Oe((X.left-se.left)*he),m.style.top=Oe((X.top-se.top)*Z),m.style.width=Oe((X.right-X.left)*he),m.style.height=Oe((X.bottom-X.top)*Z),e.style.setProperty("--bc-guide-width",Oe(Math.max(1,V.right-V.left-12)*he)),e.style.setProperty("--bc-guide-x",Oe((be-se.left)*he)),e.style.setProperty("--bc-guide-y",Oe((Le-se.top)*Z)),v&&e.classList.toggle("avatar-on-right",be+ke.width<=X.left));let Ge=(v?ee:t).getBoundingClientRect(),Ye=(X.left+X.right)/2-(Ge.left+Ge.width/2),ze=(X.top+X.bottom)/2-(Ge.top+Ge.height/2),qe=Math.hypot(Ye,ze)||1;return $.nx=Ye/qe,$.ny=ze/qe,N&&de(V,he,Z,!0),r.guideTravel?.phase==="walk"?(r.guideDirection=null,null):(v&&!N&&(r.tourPointing=!0),r.guideDirection??(r.guideDirection={x:0,y:0}),r.guideDirection.x=$.nx,r.guideDirection.y=$.ny,$)}function fe(J,V){v&&q();let se=Qr(d,J);return se?(D(se,J,V),!0):(q(f.activeElement===g),!1)}function D(J,V,se){Ee();let he=t.getBoundingClientRect(),Z=f.activeElement!=null,X=P&&v;!P&&n==="inline"&&(b=document.createElement("div"),b.style.height=e.getBoundingClientRect().height+"px",a.before(b),document.body.append(a)),P=J,k=V,z=P.parentElement,ae="",Ao.delete(q),Ao.add(q),document.addEventListener("keydown",Xr),w=!1,Y=performance.now(),O=Jr(P);let ge=(P.getAttribute("aria-label")||P.querySelector("h1,h2,h3,h4,h5,h6")?.textContent||P.matches("button,a,label,summary,h1,h2,h3,h4,h5,h6")&&P.textContent||k).trim();N&&(N.name=ge),T.textContent=(N?"Walking to ":"Showing ")+ge,E.textContent=se,E.scrollTop=0,p.hidden=!1,m.hidden=!0,m.style.borderRadius=getComputedStyle(P).borderRadius;let Oe=x(),ke=p.getBoundingClientRect();e.style.setProperty("--bc-guide-width",Math.max(1,Oe.right-Oe.left-12)+"px"),X||(e.style.setProperty("--bc-guide-x",ea(he.left,Oe.left+6,Oe.right-260)-ke.left+"px"),e.style.setProperty("--bc-guide-y",ea(he.top,Oe.top+6,Oe.bottom-110)-ke.top+"px")),e.classList.remove("is-minimized"),e.classList.add("is-guiding"),i(),Z&&!X&&(v?C.disabled?U:C:g).focus({preventScroll:!0});let be=P.getBoundingClientRect(),Le=xr(be,Oe,O);if(Le.left>be.left||Le.top>be.top||Le.right<be.right||Le.bottom<be.bottom){let ve=me.matches?"instant":"smooth";if(o)for(let{node:Ge,x:Ye,y:ze}of O){if(Ge!==s&&!s.contains(Ge))break;let qe=Ge.getBoundingClientRect(),Se=P.getBoundingClientRect(),Ue=Ye&&(Se.left<qe.left||Se.right>qe.right)?Se.left-qe.left:0,$e=ze&&(Se.top<qe.top||Se.bottom>qe.bottom)?Se.top-qe.top:0;(Ue||$e)&&(v&&ve==="smooth"&&K.push(Ge),Ge.scrollBy({left:Ue,top:$e,behavior:ve}))}else v&&ve==="smooth"&&(K=O.map(Ge=>Ge.node),document.scrollingElement&&K.push(document.scrollingElement)),P.scrollIntoView({block:be.height>(Oe.bottom-Oe.top)*.7?"start":"center",inline:"nearest",behavior:ve})}oe()}return{start:fe,startTour:ie,end:q,refresh:oe,get currentStop(){return v?.stops[v.index]}}}async function ai(e){if(typeof DecompressionStream=="function"){let t=new DecompressionStream("gzip"),a=t.writable.getWriter();a.write(e),a.close();let s=new Response(t.readable);return new Uint8Array(await s.arrayBuffer())}throw new Error("This browser does not support DecompressionStream('gzip'); use external wasmUrl mode.")}function oi(e){let t=String(e).replace(/\s+/g,""),a=atob(t),s=new Uint8Array(a.length);for(let n=0;n<a.length;n++)s[n]=a.charCodeAt(n);return s}var en=new Map;async function fc({wasmUrl:e,wasmBytes:t,embeddedWasmGzBase64:a,bindTTSFn:s}={}){let n=a?"__embedded_gz__":t?"__raw_bytes__":String(e||"./tts.wasm");if(en.has(n))return en.get(n);let r=(async()=>{let i;if(t)({instance:i}=await WebAssembly.instantiate(t,{}));else if(a){let h=oi(a),c=await ai(h);({instance:i}=await WebAssembly.instantiate(c,{}))}else{let h=e||"./tts.wasm";if(typeof WebAssembly.instantiateStreaming=="function")try{({instance:i}=await WebAssembly.instantiateStreaming(fetch(h),{}))}catch{let c=await fetch(h);if(!c.ok)throw new Error(`Failed to load tts.wasm from ${h} (${c.status})`);({instance:i}=await WebAssembly.instantiate(await c.arrayBuffer(),{}))}else{let c=await fetch(h);if(!c.ok)throw new Error(`Failed to load tts.wasm from ${h} (${c.status})`);({instance:i}=await WebAssembly.instantiate(await c.arrayBuffer(),{}))}}let l=i.exports;if(typeof s=="function")return s(l);let u=new TextDecoder().decode(new Uint8Array(l.memory.buffer,l.tts_glue_ptr(),l.tts_glue_len()));return Function("wasm",u)(l)})();return en.set(n,r),r.catch(()=>en.delete(n)),r}function gc(e,t){if(t.neuralBytes)return t.neuralBytes;if(t.embeddedNeuralGzBase64)return ai(oi(t.embeddedNeuralGzBase64));if(e.neuralUrl)return Mn(e.neuralUrl);let a=new URL(e.wasmUrl||"./tts.wasm",document.baseURI),s=new URL("neural.ttsn",a);return a.searchParams.has("v")&&s.searchParams.set("v",a.searchParams.get("v")),Mn(s.href)}var Ec=`
:host {
  all: initial;
  font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
  color: #181715;
  box-sizing: border-box;
  -webkit-font-smoothing: antialiased;
}
*, *::before, *::after {
  box-sizing: border-box;
}
.bc-ic {
  width: 15px;
  height: 15px;
  flex: none;
  fill: none;
  stroke: currentColor;
  stroke-width: 2;
  stroke-linecap: round;
  stroke-linejoin: round;
}
.bc-ic.solid {
  fill: currentColor;
  stroke: none;
}
button:focus-visible,
.bc-stage-card:focus-visible {
  outline: 2px solid #6aa6ff;
  outline-offset: 2px;
}
.bc-root {
  position: fixed;
  z-index: 2147483000;
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 10px;
  pointer-events: none;
  padding-bottom: env(safe-area-inset-bottom, 0px);
}
.bc-root.pos-bottom-right {
  right: 20px;
  bottom: 20px;
  align-items: flex-end;
}
.bc-root.pos-bottom-left {
  left: 20px;
  bottom: 20px;
  align-items: flex-start;
}
.bc-root.pos-inline,
.bc-root.pos-contained {
  position: relative;
  right: auto;
  left: auto;
  bottom: auto;
  z-index: 20;
  align-items: center;
}
.bc-root.pos-contained {
  position: absolute;
  right: 16px;
  bottom: 16px;
  align-items: flex-end;
}
.bc-root.pos-contained.pos-bottom-left {
  left: 16px;
  right: auto;
  align-items: flex-start;
}

/* Companion Row: Chat Drawer + Avatar Stage side by side on desktop */
.bc-companion-row {
  display: flex;
  align-items: flex-end;
  gap: 12px;
  max-width: calc(100vw - 28px);
}
.pos-bottom-left .bc-companion-row {
  flex-direction: row-reverse;
}

/* Avatar Stage */
.bc-stage-wrap {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: center;
  transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1);
}
.bc-stage-slot { display: contents; }
.bc-stage-card {
  pointer-events: auto;
  position: relative;
  width: var(--bc-w, 168px);
  height: var(--bc-h, 204px);
  cursor: pointer;
  user-select: none;
  filter: drop-shadow(0 12px 26px rgba(10, 14, 26, 0.3));
  border-radius: 20px;
  transition: width 0.24s ease, height 0.24s ease, transform 0.18s ease;
}
.bc-stage-card:hover {
  transform: translateY(-2px);
}
.bc-stage-card.shape-circle {
  width: var(--bc-orb, 152px);
  height: var(--bc-orb, 152px);
  border-radius: 50%;
}
.bc-stage-card canvas[hidden] { display: none; }
.bc-stage-card canvas {
  position: absolute;
  inset: 0;
  pointer-events: none;
  width: 100%;
  height: 100%;
  display: block;
}

/* Minimized Pill */
.bc-minimized-pill {
  pointer-events: auto;
  display: none;
  align-items: center;
  gap: 9px;
  padding: 8px 14px 8px 10px;
  border-radius: 999px;
  background: #0d1322;
  color: #f4f7ff;
  border: 1px solid rgba(255,255,255,0.14);
  box-shadow: 0 8px 24px rgba(0,0,0,0.28);
  cursor: pointer;
  font: inherit;
  font-size: 13.5px;
  font-weight: 600;
}
.bc-root.is-minimized .bc-companion-row {
  display: none;
}
.bc-root.is-minimized .bc-minimized-pill {
  display: inline-flex;
}
.bc-pill-dot {
  width: 10px;
  height: 10px;
  border-radius: 50%;
  background: #34d6bf;
  box-shadow: 0 0 0 3px rgba(52, 214, 191, 0.24);
}

/* Floating Speech Caption Bubble */
.bc-caption {
  position: absolute;
  bottom: calc(100% + 8px);
  right: 0;
  min-width: 180px;
  max-width: 260px;
  padding: 9px 12px;
  border-radius: 13px;
  background: rgba(13, 19, 34, 0.95);
  color: rgba(244, 247, 255, 0.72);
  font-size: 12.8px;
  line-height: 1.42;
  box-shadow: 0 8px 22px rgba(0,0,0,0.24);
  border: 1px solid rgba(255,255,255,0.12);
  opacity: 0;
  transform: translateY(6px);
  transition: opacity 0.18s ease, transform 0.18s ease;
}
.pos-bottom-left .bc-caption {
  right: auto;
  left: 0;
}
.bc-caption.visible {
  pointer-events: auto;
  opacity: 1;
  transform: translateY(0);
}
.bc-caption .said {
  color: #f4f7ff;
}
.bc-caption mark {
  background: #b83353;
  color: #ffffff;
  padding: 0 3px;
  border-radius: 4px;
}

/* Tap-to-Speak Prompt Badge */
.bc-unmute-prompt {
  position: absolute;
  top: 8px;
  left: 50%;
  transform: translateX(-50%);
  white-space: nowrap;
  padding: 4px 10px;
  border-radius: 999px;
  background: #1a5fe6;
  color: #ffffff;
  font-size: 11.5px;
  font-weight: 650;
  box-shadow: 0 4px 12px rgba(26, 95, 230, 0.45);
  animation: bcPulse 2s infinite;
  pointer-events: none;
}
@keyframes bcPulse {
  0%, 100% { transform: translateX(-50%) scale(1); }
  50% { transform: translateX(-50%) scale(1.05); }
}

/* Stage Mini Controls Dock */
.bc-controls {
  pointer-events: auto;
  margin-top: 6px;
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 4px;
  border-radius: 999px;
  background: rgba(13, 19, 34, 0.92);
  -webkit-backdrop-filter: blur(8px);
  backdrop-filter: blur(8px);
  border: 1px solid rgba(255,255,255,0.12);
  box-shadow: 0 4px 14px rgba(0,0,0,0.22);
}
.bc-btn {
  appearance: none;
  border: none;
  background: transparent;
  color: #dbe3f4;
  min-width: 30px;
  height: 30px;
  padding: 0 9px;
  border-radius: 999px;
  font: inherit;
  font-size: 12px;
  font-weight: 600;
  cursor: pointer;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  transition: background 0.14s ease, color 0.14s ease;
}
.bc-btn:hover {
  background: rgba(255,255,255,0.14);
  color: #ffffff;
}
.bc-btn.accent {
  background: #1a5fe6;
  color: #ffffff;
}
.bc-btn.accent:hover {
  background: #2f71f0;
}

/* AIML Q&A Chat Panel */
.bc-chat {
  pointer-events: auto;
  width: 332px;
  max-width: calc(100vw - 28px);
  max-height: min(460px, 72dvh);
  display: none;
  flex-direction: column;
  background: #ffffff;
  color: #0d1322;
  border-radius: 18px;
  border: 1px solid rgba(13, 19, 34, 0.12);
  box-shadow: 0 18px 44px -10px rgba(13, 19, 34, 0.34);
  overflow: hidden;
}
.bc-chat.open {
  display: flex;
  animation: bcChatIn 0.2s cubic-bezier(0.22, 1, 0.36, 1) both;
}
.bc-root [hidden], .bc-root.customizing .bc-chat:not(.bc-customizer) { display: none; }
.bc-customizer { width: 306px; }
.bc-look-body { overflow-y: auto; overscroll-behavior: contain; min-height: 0; padding: 15px; }
.bc-look-fields, .bc-look-colors { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.bc-look-fields label, .bc-look-colors label { color: #3b4556; font: 600 12px/1.35 system-ui, sans-serif; }
.bc-look-fields label { display: grid; gap: 5px; }
.bc-look-fields select {
  width: 100%; min-width: 0; padding: 7px 4px; border-radius: 7px; border: 1px solid #c8d0df;
  color: #202837; background: #fff; font: 400 13px/1.3 system-ui, sans-serif;
}
.bc-look-colors { border-top: 1px solid #e1e5ec; margin-top: 14px; padding-top: 13px; gap: 8px 12px; }
.bc-look-colors label { display: flex; align-items: center; justify-content: space-between; gap: 4px; }
.bc-look-colors input {
  appearance: none; box-sizing: border-box; width: 35px; height: 30px; padding: 3px; border: 1px solid #c8d0df;
  border-radius: 8px; background: #fff; cursor: pointer;
}
.bc-look-colors input::-webkit-color-swatch-wrapper { padding: 0; }
.bc-look-colors input::-webkit-color-swatch { border: 0; border-radius: 4px; }
.bc-look-colors input::-moz-color-swatch { border: 0; border-radius: 4px; }
.bc-look-footer {
  display: flex; align-items: center; justify-content: space-between; flex: none; padding: 9px 13px;
  border-top: 1px solid #e1e5ec; background: #f6f8fb;
}
.bc-look-reset { border: 0; background: transparent; color: #374257; padding: 6px 0; font: 600 12px system-ui; cursor: pointer; }
.bc-look-reset:disabled { opacity: .5; cursor: default; }
.bc-customizer :focus-visible { outline: 2px solid #3549ca; outline-offset: 2px; }
.bc-look-toggle[aria-expanded="true"] { background: #e6eaff; color: #192558; }
@keyframes bcChatIn {
  from { opacity: 0; transform: translateY(8px) scale(0.98); }
}
.bc-chat-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 11px 12px 11px 14px;
  background: #0d1322;
  color: #f4f7ff;
}
.bc-chat-title {
  display: flex;
  flex-direction: column;
  min-width: 0;
}
.bc-chat-title strong {
  font-size: 13.5px;
  font-weight: 700;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.bc-chat-title span {
  font-size: 11.5px;
  color: #8fa0c2;
}
.bc-chat-close {
  appearance: none;
  border: none;
  background: rgba(255,255,255,0.1);
  color: #cbd5e1;
  width: 28px;
  height: 28px;
  flex: none;
  border-radius: 50%;
  cursor: pointer;
  font-size: 15px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
}
.bc-chat-close:hover {
  background: rgba(255,255,255,0.2);
  color: #ffffff;
}
.bc-chat-head,
.bc-chips,
.bc-form {
  flex: none;
}
.bc-messages {
  /* The log is the only part that shrinks, so the input row is never clipped in short layouts. */
  flex: 1 1 auto;
  overflow-y: auto;
  padding: 12px;
  display: flex;
  flex-direction: column;
  gap: 8px;
  background: #f3f5f9;
  min-height: 84px;
}
.bc-msg {
  max-width: 86%;
  padding: 8.5px 12px;
  border-radius: 13px;
  font-size: 13.2px;
  line-height: 1.45;
  overflow-wrap: anywhere;
}
.bc-msg.bot {
  align-self: flex-start;
  background: #ffffff;
  color: #0d1322;
  border: 1px solid #dbe1ec;
  border-bottom-left-radius: 4px;
}
.bc-msg.user {
  align-self: flex-end;
  background: #1a5fe6;
  color: #ffffff;
  border-bottom-right-radius: 4px;
}
.bc-msg a {
  color: #1a5fe6;
  text-decoration: underline;
  text-underline-offset: 2px;
}
.bc-msg a:focus-visible {
  outline: 2px solid #1a5fe6;
  outline-offset: 2px;
  border-radius: 3px;
}
.bc-chips {
  display: flex;
  flex-wrap: wrap;
  gap: 5px;
  padding: 7px 10px;
  background: #f3f5f9;
  border-top: 1px solid #e3e8f0;
}
.bc-chips:empty {
  display: none;
}
.bc-chip {
  appearance: none;
  border: 1px solid #c8d0df;
  background: #ffffff;
  color: #2a3348;
  padding: 4px 10px;
  border-radius: 999px;
  font: inherit;
  font-size: 11.8px;
  font-weight: 550;
  cursor: pointer;
  transition: background 0.12s ease, border-color 0.12s ease;
}
.bc-chip:hover {
  background: #edf3ff;
  border-color: #1a5fe6;
  color: #1a5fe6;
}
.bc-form {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 8px 10px;
  background: #ffffff;
  border-top: 1px solid #e3e8f0;
}
.bc-input {
  flex: 1;
  min-width: 0;
  border: 1px solid #c8d0df;
  border-radius: 999px;
  padding: 8px 13px;
  font: inherit;
  font-size: 16px; /* stops iOS Safari zooming the page on focus */
  background: #f7f9fc;
  color: #0d1322;
  outline: none;
}
.bc-input:focus {
  border-color: #1a5fe6;
  background: #ffffff;
  box-shadow: 0 0 0 3px rgba(26, 95, 230, 0.16);
}
.bc-send {
  appearance: none;
  border: none;
  background: #1a5fe6;
  color: #ffffff;
  width: 36px;
  height: 36px;
  border-radius: 50%;
  cursor: pointer;
  font-size: 14px;
  font-weight: 700;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.bc-send:hover {
  background: #124bc0;
}
.bc-send .bc-ic {
  width: 17px;
  height: 17px;
}

/* Mobile Responsive Layout (Viewport <= 640px OR Narrow Preview Container): Keep Speaking Avatar Visible Above Chat! */
.bc-root.is-narrow-host.pos-contained {
  right: 10px;
  left: 10px;
  bottom: 10px;
  align-items: flex-end;
}
.bc-root.is-narrow-host .bc-companion-row {
  flex-direction: column-reverse;
  align-items: flex-end;
  gap: 8px;
  width: 100%;
}
.bc-root.is-narrow-host.pos-bottom-left .bc-companion-row {
  flex-direction: column-reverse;
  align-items: flex-start;
}
.bc-root.is-narrow-host .bc-stage-card {
  width: 114px;
  height: 138px;
}
.bc-root.is-narrow-host .bc-stage-card.shape-circle {
  width: 108px;
  height: 108px;
}
.bc-root.is-narrow-host:is(.chat-is-open,.customizing) .bc-stage-card {
  width: 88px;
  height: 104px;
}
.bc-root.is-narrow-host:is(.chat-is-open,.customizing) .bc-stage-card.shape-circle {
  width: 84px;
  height: 84px;
}
.bc-root.is-narrow-host .bc-chat {
  width: 100%;
  max-width: 100%;
  max-height: 340px;
}
.bc-root.is-narrow-host.pos-contained .bc-customizer {
  max-height: min(390px, calc(var(--bc-host-h, 520px) - 182px), calc(100dvh - 192px));
}
.bc-root.is-narrow-host .bc-stage-wrap { max-width: 100%; }
.bc-root.is-narrow-host .bc-controls { max-width: 100%; gap: 2px; flex-wrap: wrap; justify-content: center; }
.bc-root.is-narrow-host .bc-btn {
  min-height: 34px;
  padding: 0 6px;
}

@media (max-width: 640px) {
  .bc-root.pos-bottom-right,
  .bc-root.pos-bottom-left,
  .bc-root.pos-contained {
    right: 10px;
    left: 10px;
    bottom: 10px;
    align-items: flex-end;
  }
  .bc-companion-row {
    flex-direction: column-reverse;
    align-items: flex-end;
    gap: 8px;
    width: 100%;
  }
  .pos-bottom-left .bc-companion-row {
    flex-direction: column-reverse;
    align-items: flex-start;
  }
  .bc-stage-card {
    width: 116px;
    height: 140px;
  }
  .bc-stage-card.shape-circle {
    width: 110px;
    height: 110px;
  }
  .bc-root:is(.chat-is-open,.customizing) .bc-stage-card {
    width: 88px;
    height: 104px;
  }
  .bc-root:is(.chat-is-open,.customizing) .bc-stage-card.shape-circle {
    width: 84px;
    height: 84px;
  }
  .bc-chat {
    width: 100%;
    max-width: 100%;
    max-height: 52dvh;
  }
  .bc-btn {
    min-height: 34px;
    padding: 0 10px;
  }
  .bc-customizer { max-height: min(398px, calc(100dvh - 186px - env(safe-area-inset-bottom, 0px))); }
  .bc-look-fields select { font-size: 16px; }
}
@media (max-width: 640px) and (min-height: 600px) {
  .bc-root.customizing:not(.is-narrow-host) .bc-stage-card { width: 136px; height: 164px; }
  .bc-root.customizing:not(.is-narrow-host) .bc-stage-card.shape-circle { width: 136px; height: 136px; }
  .bc-customizer { max-height: min(398px, calc(100dvh - 250px - env(safe-area-inset-bottom, 0px))); }
}
@media (max-width: 360px) {
  .bc-controls { gap: 2px; }
  .bc-controls .bc-btn { padding: 0 6px; }
}
/* Keep the input and avatar in view on short landscape screens. */
@media (max-height: 540px) {
  .bc-messages { min-height: 0; }
  .bc-chips { max-height: 52px; overflow-y: auto; }
}
@media (max-width: 640px) and (max-height: 490px) {
  .bc-root.chat-is-open:not(.is-guiding,.customizing) .bc-stage-wrap { flex-direction: row; gap: 8px; }
  .bc-root.chat-is-open:not(.is-guiding,.customizing) .bc-stage-card { width: 62px; height: 72px; }
  .bc-root.chat-is-open:not(.is-guiding,.customizing) .bc-stage-card.shape-circle { height: 62px; }
  .bc-root.chat-is-open .bc-chat:not(.bc-customizer) { max-height: calc(100dvh - 112px - env(safe-area-inset-bottom, 0px)); }
  .bc-root.chat-is-open .bc-controls .bc-btn { padding: 0 6px; }
  .bc-root.chat-is-open .bc-look-toggle span { display: none; }
}


.bc-guide-layer { position: fixed; inset: 0; pointer-events: none; z-index: 2147483001; overflow: hidden; }
.bc-guide-layer.is-contained { position: absolute; z-index: 21; }
.bc-guide-layer[hidden], .bc-guide-ring[hidden], .bc-guide-summary { display: none; }
.bc-guide-ring {
  position: absolute; pointer-events: none; border: 3px solid #544bd1;
  box-shadow: inset 0 0 0 2px #fff, 0 0 0 2px #fff, 0 0 12px #25207155;
}
.bc-root.is-guiding {
  position: fixed; right: auto; bottom: auto; left: var(--bc-guide-x); top: var(--bc-guide-y);
  z-index: 2147483002;
  width: min(260px, var(--bc-guide-width)); max-width: none; padding: 0;
  transition: left .23s ease-out, top .23s ease-out;
}
.bc-root.pos-contained.is-guiding { position: absolute; z-index: 22; }
.bc-root.is-guiding .bc-companion-row { display: block; max-width: none; width: 100%; }
.bc-root.is-guiding .bc-stage-wrap {
  display: flex; flex-direction: row; align-items: center; width: 100%; gap: 4px;
  padding: 5px 8px 5px 2px; color: #24253a; background: #fff; border: 1px solid #d6d1ed;
  border-radius: 15px; box-shadow: 0 6px 22px #17132d33;
}
.bc-root.avatar-on-right .bc-stage-wrap { flex-direction: row-reverse; padding: 5px 2px 5px 8px; }
.bc-root.is-guiding .bc-stage-slot { display: block; flex: 0 0 37%; }
.bc-root.is-guiding .bc-stage-wrap .bc-stage-card[role] {
  width: 100%; height: 107px; filter: none; transform: none; transition: none;
}
.bc-root.is-guiding :is(.bc-chat, .bc-controls, .bc-caption, .bc-unmute-prompt) { display: none; }
.bc-root.is-guiding .bc-guide-summary {
  pointer-events: auto;
  display: grid; min-width: 0; flex: 1; gap: 3px;
  font: 13px/1.35 system-ui, sans-serif;
}
.bc-guide-label { font-weight: 700; display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 2; overflow: hidden; overflow-wrap: anywhere; color: #343056; }
.bc-guide-answer { max-height: 4.05em; overflow-y: auto; overflow-wrap: anywhere; overscroll-behavior: contain; }
.bc-guide-answer:empty { display: none; }
.bc-guide-back {
  justify-self: start; border: 0; border-radius: 5px; padding: 4px 0; background: transparent;
  color: #3f37a2; font: 650 12px/1.4 system-ui, sans-serif; cursor: pointer;
}
.bc-guide-back:hover { text-decoration: underline; }
.bc-tour-progress, .bc-tour-controls { display: none; }
.bc-root.is-touring { width: min(304px, var(--bc-guide-width)); transition: none; }
.bc-root.is-touring .bc-stage-slot { height: 120px; }
.bc-root.is-touring .bc-stage-wrap .bc-stage-card[role] { height: 100%; }
.bc-root.is-travelling .bc-stage-wrap .bc-stage-card[role] {
  transform: translate3d(var(--bc-walk-x, 0px), var(--bc-walk-y, 0px), 0);
  pointer-events: none; z-index: 1;
}
.bc-root.is-travelling .bc-guide-answer { visibility: hidden; }
.bc-root.is-travelling .bc-stage-wrap { background: transparent; border-color: transparent; box-shadow: none; }
.bc-root.is-travelling .bc-guide-summary { position: relative; isolation: isolate; }
.bc-root.is-travelling .bc-guide-summary::before {
  content: ""; position: absolute; z-index: -1; inset: -6px; background: #fff;
  border: 1px solid #d6d1ed; border-radius: 12px; box-shadow: 0 4px 16px #17132d22;
}
.bc-root.is-touring .bc-guide-back { display: none; }
.bc-root.is-touring .bc-tour-progress { display: block; color: #58516d; font: 600 11px/1.4 system-ui, sans-serif; }
.bc-root.is-touring .bc-tour-controls { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 3px; }
.bc-tour-controls button {
  min-height: 32px; padding: 3px 7px; border-radius: 6px; border: 1px solid #d6d1ed;
  background: white; color: #38325d; font: 600 12px/1.3 system-ui, sans-serif; cursor: pointer;
}
.bc-tour-controls .bc-tour-next:not(:disabled), .bc-tour-controls .bc-tour-next:disabled + .bc-tour-finish {
  background: #463baf; border-color: #463baf; color: white;
}
.bc-tour-controls button:disabled { opacity: .44; cursor: default; }
.bc-tour-controls button:focus-visible { outline: 2px solid #4239a9; outline-offset: 2px; }
@media (pointer: coarse), (max-width: 640px) {
  .bc-tour-controls button { min-width: 44px; min-height: 44px; }
}
@media (prefers-reduced-motion: reduce) { .bc-root.is-guiding { transition: none; } }

@media (prefers-reduced-motion: reduce) {
  *, *::before, *::after {
    animation: none !important;
    transition: none !important;
  }
}
`,vt={look:'<svg class="bc-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 21a9 9 0 1 1 9-9c0 2.5-1.5 4-4 4h-2a1.5 1.5 0 0 0-1.3 2.3l.4.6C15 20.2 13.7 21 12 21Z"/><circle cx="7.5" cy="11" r=".8"/><circle cx="10" cy="7" r=".8"/><circle cx="15" cy="8" r=".8"/></svg>',play:'<svg class="bc-ic solid" viewBox="0 0 24 24" aria-hidden="true"><path d="M7.5 4.8v14.4a.6.6 0 0 0 .92.5l11.3-7.2a.6.6 0 0 0 0-1L8.42 4.3a.6.6 0 0 0-.92.5z"/></svg>',stop:'<svg class="bc-ic solid" viewBox="0 0 24 24" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2.2"/></svg>',chat:'<svg class="bc-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/></svg>',volume:'<svg class="bc-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 5 6 9H2v6h4l5 4z"/><path d="M15.5 8.5a5 5 0 0 1 0 7"/><path d="M18.8 5.2a9.5 9.5 0 0 1 0 13.6"/></svg>',muted:'<svg class="bc-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M11 5 6 9H2v6h4l5 4z"/><path d="m22 9-6 6"/><path d="m16 9 6 6"/></svg>',minus:'<svg class="bc-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/></svg>',close:'<svg class="bc-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>',send:'<svg class="bc-ic" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 19V5"/><path d="m6 11 6-6 6 6"/></svg>'},ti={compact:{w:136,h:166,orb:126},standard:{w:172,h:210,orb:158},large:{w:216,h:262,orb:196}},Oc=/(https?:\/\/[^\s<>"']+|www\.[^\s<>"']+\.[a-z]{2,}[^\s<>"']*|[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}|\+?\d[\d ().-]{6,}\d)/gi;function yc(e,t){let a=0;for(let s of t.matchAll(Oc)){let n=s[0].replace(/[.,!?;:)]+$/,""),r="";if(/^https?:\/\//i.test(n))r=n;else if(/^www\./i.test(n))r=`https://${n}`;else if(n.includes("@"))r=`mailto:${n}`;else{let l=n.replace(/\D/g,"");(n.startsWith("+")||l.length>=9)&&(r=`tel:${n.replace(/[^\d+]/g,"")}`)}if(!r)continue;e.append(t.slice(a,s.index));let i=document.createElement("a");i.href=r,i.textContent=n,r.startsWith("http")&&(i.target="_blank",i.rel="noopener noreferrer"),e.append(i),a=s.index+n.length}e.append(t.slice(a))}async function ni(e={},t={}){let a={name:"Aria",role:"Website Companion",company:"bot.computer",website:typeof location<"u"?location.origin:"https://bot.computer",greeting:"Hi! Welcome to our website! Ask me anything below.",position:"bottom-right",size:"standard",autoGreet:!1,eyeTracking:!0,showCaptions:!0,chatEnabled:!0,speechEnabled:!0,chatStartOpen:!1,allowVisitorCustomization:!1,baseBrain:!0,facts:{},rememberChat:!0,persona:null,wasmUrl:"./tts.wasm",voiceEngine:"neural",aimlUrl:"",aimlXml:e.aimlUrl?"":Zo.concierge.xml,voice:{gender:"female",pitchHz:192,speed:1.05,expressiveness:1.06},avatar:{...jt},...e};a.avatar={...jt,...e.avatar||{}},a.persona=La(a.persona),a.persona&&e.greeting===void 0&&(a.greeting=Bo(a.persona,a));let s=()=>a.persona?a.persona.mood:"",n=document.createElement("div");n.className="bot-computer-widget-host";let r=document.body;if((a.position==="inline"||a.position==="contained")&&a.container){let M=typeof a.container=="string"?document.querySelector(a.container):a.container;M&&(r=M)}r.appendChild(n);let i=n.attachShadow({mode:"open"}),l=document.createElement("style");l.textContent=Ec,i.appendChild(l);let u=ti[a.size]||ti.standard,h=a.position==="bottom-left"?"pos-bottom-left":a.position==="inline"?"pos-inline":a.position==="contained"?`pos-contained ${a.align==="left"?"pos-bottom-left":""}`:"pos-bottom-right",c=document.createElement("div");c.className=`bc-root ${h}`,c.style.setProperty("--bc-w",`${u.w}px`),c.style.setProperty("--bc-h",`${u.h}px`),c.style.setProperty("--bc-orb",`${u.orb}px`),c.innerHTML=`
    <button type="button" class="bc-minimized-pill" part="pill">
      <span class="bc-pill-dot"></span>
      <span class="bc-pill-label"></span>
    </button>
    <div class="bc-companion-row">
      <section class="bc-chat">
        <header class="bc-chat-head">
          <div class="bc-chat-title">
            <strong class="bc-head-name"></strong>
            <span class="bc-head-status">Ready</span>
          </div>
          <button type="button" class="bc-chat-close" title="Close chat" aria-label="Close chat">${vt.close}</button>
        </header>
        <div class="bc-messages" role="log" aria-live="polite"></div>
        <div class="bc-chips"></div>
        <form class="bc-form">
          <input type="text" class="bc-input" placeholder="Ask a question\u2026" autocomplete="off" aria-label="Your question" />
          <button type="submit" class="bc-send" title="Send" aria-label="Send">${vt.send}</button>
        </form>
      </section>

      <section id="bc-look" class="bc-chat bc-customizer" aria-label="Customize avatar" hidden>
        <header class="bc-chat-head">
          <div class="bc-chat-title"><strong>Customize avatar</strong><span>Only your view changes</span></div>
          <button type="button" class="bc-chat-close bc-look-close" aria-label="Close customizer">${vt.close}</button>
        </header>
        <div class="bc-look-body">
          <div class="bc-look-fields"></div>
          <div class="bc-look-colors"></div>
        </div>
        <footer class="bc-look-footer">
          <button type="button" class="bc-look-reset">Restore original look</button>
          <button type="button" class="bc-btn accent bc-look-done">Done</button>
        </footer>
      </section>
      <div class="bc-stage-wrap">
        <div class="bc-caption" aria-live="off"></div>
        <div class="bc-stage-slot">
          <div class="bc-stage-card" role="button" tabindex="0">
            <canvas width="360" height="440"></canvas>
            <canvas class="bc-model" width="360" height="440" aria-hidden="true"></canvas>
            <div class="bc-unmute-prompt" hidden>Tap to hear</div>
          </div>
        </div>
        <div class="bc-guide-summary">
          <div role="status" aria-atomic="true"><span id="bc-tour-progress" class="bc-tour-progress"></span><strong id="bc-guide-label" class="bc-guide-label"></strong></div>
          <div id="bc-guide-answer" class="bc-guide-answer"></div>
          <button type="button" class="bc-guide-back" aria-describedby="bc-guide-label bc-guide-answer">\u2190 Back to chat</button>
          <div class="bc-tour-controls" role="group" aria-label="Tour navigation" aria-describedby="bc-tour-progress bc-guide-label bc-guide-answer">
            <button type="button" class="bc-tour-prev">Back</button>
            <button type="button" class="bc-tour-next">Next</button>
            <button type="button" class="bc-tour-finish">Finish</button>
          </div>
        </div>
        <div class="bc-controls">
          <button type="button" class="bc-btn bc-speak-btn" title="Speak the greeting">${vt.play}<span>Speak</span></button>
          <button type="button" class="bc-btn accent bc-ask-btn" title="Ask a question">${vt.chat}<span>Ask</span></button>
          <button type="button" class="bc-btn bc-look-toggle" aria-label="Customize avatar" title="Customize avatar" aria-controls="bc-look" aria-expanded="false" hidden>${vt.look}<span>Customize</span></button>
          <button type="button" class="bc-btn bc-mute-btn" title="Mute" aria-label="Mute" aria-pressed="false">${vt.volume}</button>
          <button type="button" class="bc-btn bc-min-btn" title="Minimize" aria-label="Minimize">${vt.minus}</button>
        </div>
      </div>
    </div>
  `,i.appendChild(c);let o=c.querySelector("canvas"),d=c.querySelector(".bc-model"),p=null,m=c.querySelector(".bc-stage-card"),f=c.querySelector(".bc-caption"),g=c.querySelector(".bc-unmute-prompt"),E=c.querySelector(".bc-chat"),T=c.querySelector(".bc-head-name"),R=c.querySelector(".bc-head-status"),W=c.querySelector(".bc-messages"),C=c.querySelector(".bc-chips"),U=c.querySelector(".bc-form"),$=c.querySelector(".bc-input"),ee=c.querySelector(".bc-speak-btn"),me=c.querySelector(".bc-ask-btn"),P=c.querySelector(".bc-mute-btn"),k=c.querySelector(".bc-min-btn"),O=c.querySelector(".bc-chat-close"),b=c.querySelector(".bc-minimized-pill"),w=c.querySelector(".bc-pill-label"),Y=c.querySelector(".bc-look-toggle"),z=c.querySelector(".bc-customizer"),ae=null,v=Rn(a),N=a.avatar;function K(M,re=!1){z.hidden=!M,z.classList.toggle("open",M),c.classList.toggle("customizing",M),Y.setAttribute("aria-expanded",String(M)),M?z.querySelector("select")?.focus({preventScroll:!0}):re&&Y.focus({preventScroll:!0})}function x(){let M=a.allowVisitorCustomization===!0;!M&&(z.contains(i.activeElement)||i.activeElement===Y)&&(a.chatEnabled?me:m).focus({preventScroll:!0}),Y.hidden=!M,M?ae?ae.setOwnerAvatar(a.avatar):ae=hr({panel:z,ownerAvatar:a.avatar,storageKey:t.preview?null:v,onChange:re=>{N=re}}):(K(!1),N=a.avatar)}function q(){return a.allowVisitorCustomization!==!0||ve?!1:(he.end(),c.classList.remove("is-minimized"),K(!0),!0)}Y.onclick=()=>{z.hidden?q():K(!1,!0)};for(let M of z.querySelectorAll(".bc-look-close, .bc-look-done"))M.onclick=()=>K(!1,!0);z.addEventListener("keydown",M=>{M.key==="Escape"&&(M.preventDefault(),K(!1,!0))}),x();let te="Ready",ne=M=>{ee.title=M?"Stop speaking":a.speechEnabled?"Speak the greeting":"Show the greeting",ee.innerHTML=`${M?vt.stop:vt.play}<span>${M?"Stop":a.speechEnabled?"Speak":"Greet"}</span>`};function ye(){let M=String(a.name||"Companion");T.textContent=a.role?`${M} \xB7 ${a.role}`:M,w.textContent=M,b.title=`Open ${M}`,E.setAttribute("aria-label",`Chat with ${M}`);let re=c.classList.contains("is-guiding");m.title=re?"Replay this answer":a.speechEnabled?`Click to hear ${M}`:`Show the greeting from ${M}`,m.setAttribute("aria-label",m.title)}let we=()=>{let M=a.avatar.stageShape==="circle"&&a.avatar.framing!=="cutout";m.classList.toggle("shape-circle",M)};ye(),we(),a.speechEnabled||(P.style.display="none",ne(!1)),a.chatEnabled?a.chatStartOpen&&(E.classList.add("open"),c.classList.add("chat-is-open")):me.style.display="none";let Ee=()=>{let M=a.facts&&typeof a.facts=="object"?a.facts:{},re={name:a.name,role:a.role,company:a.company,website:a.website};for(let{key:Ie}of Qo)re[Ie]=String(M[Ie]??"").trim();return re},Te=new ja({botProps:Ee(),baseXml:a.baseBrain!==!1?yo:"",persona:a.persona}),pe=()=>Te.quickChips.map(M=>({label:M,query:M}));async function Me(){let M=a.aimlXml||"";if(!M&&a.aimlUrl)try{let re=await fetch(a.aimlUrl);re.ok&&(M=await re.text())}catch(re){console.warn("[bot.computer] Could not fetch AIML XML:",re)}if(M)try{Te.loadXML(M)}catch(re){console.warn("[bot.computer] Invalid AIML XML:",re)}J(pe())}let We=[];function ie(M,re){let Ie=document.createElement("div");return Ie.className=`bc-msg ${M}`,M==="bot"?yc(Ie,String(re)):Ie.textContent=re,W.appendChild(Ie),W.scrollTop=W.scrollHeight,We.push({role:M,text:String(re)}),Ie}let de=a.rememberChat!==!1&&a.position!=="contained"&&!t.preview,oe=`bot-computer:chat:${String(a.sessionId||a.name||"bot").toLowerCase()}`;function fe(){if(de)try{sessionStorage.setItem(oe,JSON.stringify({v:1,transcript:We.slice(-40),engine:Te.exportSession(),open:E.classList.contains("open")}))}catch{}}function D(){if(!de)return!1;try{let M=JSON.parse(sessionStorage.getItem(oe)||"null");if(!M||M.v!==1||!Array.isArray(M.transcript)||!M.transcript.length)return!1;for(let re of M.transcript)re&&(re.role==="bot"||re.role==="user")&&typeof re.text=="string"&&ie(re.role,re.text);return Te.importSession(M.engine),M.open&&a.chatEnabled&&(E.classList.add("open"),c.classList.add("chat-is-open")),!0}catch{return!1}}function J(M){C.replaceChildren();for(let re of(M||[]).slice(0,5)){let Ie=typeof re=="string"?re:re.label,Pe=typeof re=="string"?re:re.query||re.label,Re=document.createElement("button");Re.type="button",Re.className="bc-chip",Re.textContent=Ie,Re.onclick=()=>kt(Pe,Ie),C.appendChild(Re)}}let V=bs();Na(V,s());let se={nx:0,ny:0,active:!1},he=ei({root:c,stage:m,host:n,parent:r,position:a.position,anim:V,onModeChange:ye,onReturn:()=>(E.classList.contains("open")?$:m).focus({preventScroll:!0}),onTourDepart:()=>{Q(),wa(V,"rest"),Ya()},onTourStop:(M,re)=>{re&&(ie("bot",Qn(M)||`[Show ${M.target}]`),fe()),Ia(M)},onTourEnd:()=>{Q(),wa(V,"rest")}}),Z=null,X=null,ge=null,Oe=null,ke=0,be=!1,Le=!1,ve=!1,Ge=0,Ye=0,ze=0,qe=null,Se=null,Ue=0,$e=M=>{if(!a.eyeTracking||ve)return;let re=o.getBoundingClientRect();if(!re.width||!re.height)return;let Ie=re.left+re.width*.5,Pe=re.top+re.height*.42;se.nx=Math.max(-1,Math.min(1,(M.clientX-Ie)/Math.max(180,window.innerWidth*.35))),se.ny=Math.max(-1,Math.min(1,(M.clientY-Pe)/Math.max(160,window.innerHeight*.35))),se.active=!0};window.addEventListener("pointermove",$e,{passive:!0});function Q(){if(ze++,ge){ge.onended=null;try{ge.stop()}catch{}ge=null}be=!1,Oe=null,dt="",Se=null,Ue=0,Na(V,s()),ne(!1),R.textContent=te}let dt="",Tt=[],It=null;function Kt(M,re){if(!a.showCaptions||!M||!M.words||!M.words.length)return;if(E.classList.contains("open")){f.classList.remove("visible");return}if(It!==M){It=M,dt="";let Xe=String(M.text||"").split(/\s+/).filter(Boolean);Tt=(Xe.length===M.words.length?Xe:M.words.map(tt=>tt.word)).map(xn)}let Ie=0,Pe=-1;for(let Xe=0;Xe<M.words.length&&re>=M.words[Xe].start;Xe++)Ie=Xe,re<M.words[Xe].end&&(Pe=Xe);let Re=`${Ie}:${Pe}`;Re!==dt&&(dt=Re,f.classList.add("visible"),clearTimeout(Ye),f.replaceChildren(),Tt.forEach((Xe,tt)=>{let rt=document.createElement(tt===Pe?"mark":"span");tt!==Pe&&(tt<Ie||tt===Ie&&Pe===-1)&&(rt.className="said"),rt.textContent=Xe,f.append(rt," ")}))}let Ae;function ua(){if(a.speechEnabled){if(Ae)return Ae;let M=fc({wasmUrl:a.wasmUrl,wasmBytes:t.wasmBytes,embeddedWasmGzBase64:t.embeddedWasmGzBase64||globalThis.__BOT_COMPUTER_EMBEDDED_WASM_GZ__,bindTTSFn:t.bindTTSFn}).then(async({TTS:re})=>{if(ve||M!==Ae)return null;let Ie=new re;try{return a.voiceEngine!=="classic"&&await ir(Ie,()=>gc(a,t)),ve||M!==Ae?null:(a.voice=Ie.configure(a.voice||"female"),Z=Ie,Ie)}finally{Ie!==Z&&Ie.free()}}).catch(re=>(ve||M!==Ae||(Ae=null,console.error("[bot.computer] TTS engine load error:",re),R.textContent="Text only (voice unavailable)"),null));return Ae=M,M}return Promise.resolve(null)}function Ya(){let M=globalThis.AudioContext||globalThis.webkitAudioContext;a.speechEnabled&&!Le&&M&&(X??(X=new M),X.state==="suspended"&&X.resume().catch(()=>{}))}async function Vt(M,{emote:re="",defaultEmote:Ie="",cues:Pe=null,cueWords:Re=0}={}){if(ve)return;Q();let Xe=ze,tt=Pe?{speechText:String(M),cues:Pe,wordCount:Re}:Oo(M),rt=tt.cues.some(ta=>ta.type==="action"),qt=re||(rt?"":Ie);qt&&wa(V,qt);let Je=()=>{Se=Ms(tt.cues),Ue=performance.now()},xe=!!Zt(tt.speechText)||tt.cues.some(ta=>ta.sound);xe&&Ya();let da=null;if(a.speechEnabled&&xe&&!Le&&X){if(!Z){if(be=!0,ne(!0),R.textContent="Loading voice\u2026",await ua(),ve||Xe!==ze)return;be=!1,ne(!1),Z&&(R.textContent=te)}da=Z}if(!da||Le){Je(),!Le&&a.showCaptions&&xe&&(f.textContent=Zt(tt.speechText),f.classList.add("visible"),clearTimeout(Ye),Ye=setTimeout(()=>f.classList.remove("visible"),Math.max(3500,Math.min(15e3,tt.wordCount*350))));return}if(X.state==="suspended")try{await X.resume()}catch{}if(ve||Xe!==ze)return;if(X.state==="suspended"){g.hidden=!1,Je();return}g.hidden=!0;let Ht=/\[[a-zA-Z_/]/.test(tt.speechText)?da.speakScript(tt.speechText):da.speak(tt.speechText);if(!Ht||!Ht.samples||!Ht.samples.length){Je();return}let Ja=X.createBuffer(1,Ht.samples.length,Ht.sampleRate);Ja.copyToChannel(Ht.samples,0),ge=X.createBufferSource(),ge.buffer=Ja,ge.connect(X.destination),Oe=Ht,Se=Ns(Ht,tt.cues,tt.wordCount),Ue=0,ke=X.currentTime+.015,be=!0,ne(!0),R.textContent="Speaking",ge.start(ke),ge.onended=()=>{wo(V,Se,1/0),Se=null,Na(V,s()),be=!1,Oe=null,dt="",ne(!1),R.textContent=te,Ye=setTimeout(()=>f.classList.remove("visible"),1600)}}async function kt(M,re){let Ie=String(M||"").trim();if(!Ie)return;let Pe=m.getBoundingClientRect();z.hidden||K(!1),E.classList.contains("open")||(E.classList.add("open"),c.classList.add("chat-is-open"),f.classList.remove("visible")),ie("user",re||Ie);let Re=Te.reply(Ie);qe=Re;let Xe=Re.tour?.length?he.startTour(Re.tour,Pe):null;Xe||(ie("bot",Qn(Re)),he.start(Re.showcase,Re.displayText||"")),J(Re.chips&&Re.chips.length?Re.chips:pe()),fe(),Xe||await Ia(Re)}async function Ia(M){Q(),he.currentStop&&wa(V,"rest");let re=ze;Ya(),await new Promise(Ie=>{requestAnimationFrame(()=>setTimeout(Ie,0)),setTimeout(Ie,80)}),!(ve||re!==ze)&&await Vt(M.speechText,{cues:M.cues,cueWords:M.cueWords})}let Sa=()=>{if(!V.guideTravel)if(be)Q();else if(c.classList.contains("is-guiding")&&qe){let M=he.currentStop||qe;Vt(M.speechText,{cues:M.cues,cueWords:M.cueWords})}else Vt(a.greeting,{defaultEmote:"wave"})};m.onclick=Sa,m.onkeydown=M=>{(M.key==="Enter"||M.key===" ")&&(M.preventDefault(),Sa())},ee.onclick=Sa;let zt=()=>{E.classList.remove("open"),c.classList.remove("chat-is-open"),fe()};me.onclick=()=>{let M=!z.hidden;M&&K(!1);let re=M||!E.classList.contains("open");E.classList.toggle("open",re),c.classList.toggle("chat-is-open",re),re&&(f.classList.remove("visible"),W.children.length||ie("bot",Zt(a.greeting)),$.focus({preventScroll:!0})),fe()},O.onclick=zt,E.addEventListener("keydown",M=>{M.key==="Escape"&&(zt(),me.focus())}),P.onclick=()=>{Le=!Le,P.innerHTML=Le?vt.muted:vt.volume,P.title=Le?"Unmute":"Mute",P.setAttribute("aria-label",P.title),P.setAttribute("aria-pressed",String(Le)),Le&&Q()},k.onclick=()=>{Q(),z.hidden||K(!1),c.classList.add("is-minimized"),b.focus({preventScroll:!0})},b.onclick=()=>{c.classList.remove("is-minimized"),k.focus({preventScroll:!0})},U.onsubmit=M=>{M.preventDefault();let re=$.value.trim();re&&($.value="",Ua=0,kt(re))};let Ua=0,ba={nx:0,ny:0,active:!0};$.addEventListener("input",()=>{let M=m.getBoundingClientRect(),re=$.getBoundingClientRect();if(!M.width||!re.width)return;let Ie=re.left+re.width/2-(M.left+M.width/2),Pe=re.top+re.height/2-(M.top+M.height*.42),Re=Math.hypot(Ie,Pe)||1;ba.nx=Ie/Re*.8,ba.ny=Pe/Re*.8,Ua=performance.now()+1500});let pa=null;if(["inline","contained"].includes(a.position)&&typeof ResizeObserver=="function"){let M=()=>{c.classList.toggle("is-narrow-host",r.clientWidth<=640),a.position==="contained"&&c.style.setProperty("--bc-host-h",`${r.clientHeight}px`)};M(),pa=new ResizeObserver(M),pa.observe(r)}let Ca=typeof IntersectionObserver!="function",To=typeof IntersectionObserver=="function"?new IntersectionObserver(([M])=>{Ca=M.isIntersecting}):null;To?.observe(m);function Fe(M){if(!ve){if(!document.hidden&&!c.classList.contains("is-minimized")){let re=he.refresh(),Ie=m.clientWidth||u.w,Pe=Math.min(2,Math.max(window.devicePixelRatio||1,256/Ie)),Re=Math.round(Ie*Pe),Xe=Math.round((m.clientHeight||u.h)*Pe);(o.width!==Re||o.height!==Xe)&&(o.width=Re,o.height=Xe);let tt=null;if(be&&Oe&&X){let rt=Math.max(0,X.currentTime-ke);tt=Rs(Oe,Math.min(rt,Oe.duration),a.voice?.pitchHz||160),Kt(Oe,rt),wo(V,Se,rt,M)}else Se&&Ue&&(wo(V,Se,(performance.now()-Ue)/1e3,M),Se.next>=Se.items.length&&(Se=null,Ue=0));if(Ws(V,M,tt,re||(performance.now()<Ua?ba:a.eyeTracking?se:null),a.voice?.pitchHz||160),Ca||V.guideTravel){let rt=c.classList.contains("is-guiding"),qt=rt?{...N,framing:"half",stageShape:"cutout",bgStyle:"transparent"}:N,Je=V.guideTravel?.phase==="walk"?"full":qt.framing,xe={framing:Je,smoothFraming:rt,showVoiceWaves:!rt};a.renderMode==="2d"?(d.hidden=!0,No(o.getContext("2d"),Re,Xe,Je===qt.framing?qt:{...qt,framing:Je},V,M,xe)):(xe.force=d.hidden,d.hidden=!1,p??(p=new Do(d,o,{orbitControls:!1,view:"front"})),p.render(qt,V,M,xe))}}Ge=requestAnimationFrame(Fe)}}if(await Me(),D(),(globalThis.requestIdleCallback||(M=>setTimeout(M,250)))(()=>{ve||Te.warmUp()}),a.chatEnabled&&a.chatStartOpen&&!W.children.length&&ie("bot",Zt(a.greeting)),Ge=requestAnimationFrame(Fe),a.autoGreet){let M=ze;ua().then(()=>{!ve&&M===ze&&!qe&&!be&&Vt(a.greeting,{defaultEmote:"wave"})})}return{hostEl:n,openCustomizer:q,say:(M,re="")=>Vt(M,{emote:re}),ask:M=>kt(M),stop:Q,emote:(M,re)=>wa(V,M,re),sound(M,re={}){let Ie=String(M||"").trim().toLowerCase().replace(/[^a-z-]/g,"");if(!Ie)return Promise.resolve();let Pe=Ie;return re.intensity!==void 0&&(Pe+=` intensity=${String(re.intensity).replace(/[^\w.]/g,"")}`),re.length!==void 0&&(Pe+=` length=${String(re.length).replace(/[^\w.]/g,"")}`),re.durationMs>0&&(Pe+=` for=${(Number(re.durationMs)/1e3).toFixed(2)}s`),Vt(`[${Pe}]`)},mood:M=>Na(V,M),clearChat(){he.end(),Q(),qe=null,W.replaceChildren(),We.length=0,Te.resetSession(),J(pe());try{sessionStorage.removeItem(oe)}catch{}},updateConfig(M={}){let re=JSON.stringify(Ee()),Ie=["name","role","company"].some(Re=>M[Re]!==void 0&&M[Re]!==a[Re]);M.name!==void 0&&(a.name=M.name),M.role!==void 0&&(a.role=M.role),M.company!==void 0&&(a.company=M.company),M.facts!==void 0&&(a.facts={...M.facts||{}});let Pe=JSON.stringify(Ee())!==re;if(M.greeting!==void 0&&(a.greeting=M.greeting),M.renderMode!==void 0&&(a.renderMode=M.renderMode),M.eyeTracking!==void 0&&(a.eyeTracking=M.eyeTracking),M.showCaptions!==void 0&&(a.showCaptions=M.showCaptions),M.chatEnabled!==void 0&&(a.chatEnabled=M.chatEnabled,me.style.display=a.chatEnabled?"":"none",a.chatEnabled||(he.end(),E.classList.remove("open"),c.classList.remove("chat-is-open"))),M.avatar&&(a.avatar={...a.avatar,...M.avatar},we()),M.allowVisitorCustomization!==void 0&&(a.allowVisitorCustomization=M.allowVisitorCustomization===!0),Ie&&!a.sessionId&&(v=Rn(a),ae=null),(Ie||M.avatar||M.allowVisitorCustomization!==void 0)&&x(),M.voice)if(Z)try{a.voice=Z.configure(M.voice)}catch{}else if(typeof M.voice=="string"||M.voice.preset||M.voice.gender&&a.voice?.gender&&M.voice.gender!==a.voice.gender)a.voice=M.voice;else{let Re=typeof a.voice=="string"?{preset:a.voice}:a.voice;a.voice={...Re,...M.voice}}if((M.speechEnabled!==void 0&&!!M.speechEnabled!==a.speechEnabled||M.voiceEngine!==void 0&&M.voiceEngine!==a.voiceEngine||M.neuralUrl!==void 0&&M.neuralUrl!==a.neuralUrl)&&(M.speechEnabled!==void 0&&(a.speechEnabled=!!M.speechEnabled),M.voiceEngine!==void 0&&(a.voiceEngine=M.voiceEngine),M.neuralUrl!==void 0&&(a.neuralUrl=M.neuralUrl),Q(),P.style.display=a.speechEnabled?"":"none",Ae=null,Z?.free(),Z=null),M.persona!==void 0&&(a.persona=La(M.persona),Te.setPersona(a.persona),Na(V,s())),M.baseBrain!==void 0&&!!M.baseBrain!=(a.baseBrain!==!1)){a.baseBrain=!!M.baseBrain;try{Te.loadBaseXML(a.baseBrain?yo:"")}catch{}}if(Pe)try{Te.setBotProps(Ee())}catch{}if(M.aimlXml!==void 0&&M.aimlXml!==a.aimlXml){he.end(),a.aimlXml=M.aimlXml;try{Te.loadXML(a.aimlXml),J(pe())}catch{}}ye()},destroy(){if(ve=!0,he.end(),cancelAnimationFrame(Ge),To?.disconnect(),p?.dispose(),Q(),window.removeEventListener("pointermove",$e),pa&&pa.disconnect(),Z)try{Z.free()}catch{}n.remove()}}}var Ac=new TextEncoder,Tc=new TextDecoder;function si(e){var T,R,W,C,U,et,es,ts,as;if(!e||!e.memory||typeof e.tts_new!="function")throw new Error("Invalid TTS WebAssembly exports object");let t=k=>{let O=Ac.encode(String(k));if(O.length===0)return[0,0];let b=e.tts_alloc(O.length);return new Uint8Array(e.memory.buffer,b,O.length).set(O),[b,O.length]},a=()=>{let k=e.tts_json_len();if(!k)return"";let O=e.tts_json_ptr();return Tc.decode(new Uint8Array(e.memory.buffer,O,k))},s=()=>JSON.parse(a()),n=(k,O)=>{let b=O();if(!b)return new Float32Array(0);let w=k();return new Float32Array(e.memory.buffer,w,b).slice()},r=()=>{let k=e.tts_bytes_len();if(!k)return new Uint8Array(0);let O=e.tts_bytes_ptr();return new Uint8Array(e.memory.buffer,O,k).slice()},i=k=>JSON.stringify(k,(O,b)=>typeof b=="number"&&!Number.isFinite(b)?"__TTS_NONFINITE__":b);e.tts_meta_json();let l=s(),u=null,h=((Date.now?Date.now():123456789)^1597463007)>>>0,c=()=>{if(typeof crypto<"u"&&typeof crypto.getRandomValues=="function"){let k=new Uint32Array(1);return crypto.getRandomValues(k),k[0]>>>0}return h=Math.imul(h,1664525)+1013904223>>>0,h},o=()=>{let k=s(),O={samples:n(e.tts_samples_ptr,e.tts_samples_len),sampleRate:k.sampleRate,duration:k.duration,text:k.text,ipa:k.ipa,words:k.words,phones:k.phones,visemes:n(e.tts_visemes_ptr,e.tts_visemes_len),visemeRate:l.visemeRate,visemeFields:l.visemeFields.slice(),acoustics:n(e.tts_acoustics_ptr,e.tts_acoustics_len),acousticFields:l.acousticFields.slice()};return k.segments&&(O.segments=k.segments),O},d=async(k,O)=>{let b=O?null:globalThis.AudioContext||globalThis.webkitAudioContext,w=O||(u??(u=b?new b:null));if(!w)throw new Error("Web Audio API (AudioContext) is not available in this environment");if(w.state==="suspended"&&await w.resume(),!k||!k.samples||k.samples.length===0)return{speech:k,stop(){},done:Promise.resolve(k)};let Y=w.createBuffer(1,k.samples.length,k.sampleRate);Y.copyToChannel(k.samples,0);let z=w.createBufferSource();z.buffer=Y,z.connect(w.destination);let ae=new Promise(v=>{z.onended=()=>v(k)});return z.start(),{speech:k,source:z,stop(){try{z.stop()}catch{}},done:ae}},p=typeof FinalizationRegistry<"u"?new FinalizationRegistry(k=>{k>0&&e.tts_drop(k)}):null,m=typeof FinalizationRegistry<"u"?new FinalizationRegistry(k=>{k>0&&e.tts_stream_drop(k)}):null;class f{constructor(O,b,w){fa(this,T);fa(this,R);fa(this,W);Ha(this,T,O),Ha(this,R,b),Ha(this,W,w),m&&m.register(this,O,this)}read(O=4800){if(!ot(this,T))return new Float32Array(0);if(e.tts_stream_read(ot(this,T),Math.max(0,Math.floor(Number(O)||0)))<0)throw new Error(a());return n(e.tts_samples_ptr,e.tts_samples_len)}get done(){return!ot(this,T)||e.tts_stream_done(ot(this,T))!==0}get duration(){return ot(this,R).duration}get position(){return ot(this,T)?e.tts_stream_position(ot(this,T)):ot(this,R).duration}get sampleRate(){return ot(this,R).sampleRate}get text(){return ot(this,R).text}get ipa(){return ot(this,R).ipa}get words(){return ot(this,R).words.map(O=>({...O}))}get visemes(){return ot(this,W).slice()}free(){ot(this,T)&&(m&&m.unregister(this),e.tts_stream_drop(ot(this,T)),Ha(this,T,0))}}T=new WeakMap,R=new WeakMap,W=new WeakMap;class g{constructor(O){fa(this,U);fa(this,C);let b=0,w=0;O!=null&&([b,w]=t(i(O)));let Y=e.tts_new(b,w);if(Y<0)throw new Error(a());Ha(this,C,Y),p&&p.register(this,Y,this)}static presets(){return structuredClone(l.presets)}static vowelNames(){return l.vowelNames.slice()}static toneBandsHz(){return Float64Array.from(l.toneBandsHz)}static voiceIds(){return l.voiceIds.slice()}static styleNames(){return l.styleNames.slice()}static sounds(){return structuredClone(l.sounds)}static soundNames(){return l.sounds.map(O=>O.id)}static noteToHz(O){let[b,w]=t(String(O)),Y=e.tts_note_to_hz(b,w);if(Y<0)throw new Error(a());return Y}static randomVoice(O){let b=O&&typeof O=="object"&&Number.isFinite(O.seed)?Math.abs(Math.trunc(O.seed))>>>0:c(),w=0,Y=0;if(O!=null&&([w,Y]=t(i(O))),e.tts_random_voice(b,w,Y)<0)throw new Error(a());return s()}configure(O){let b=_(this,U,et).call(this);if(O==null)return this.settings;let[w,Y]=t(i(O));if(e.tts_configure(b,w,Y)<0)throw new Error(a());return s()}randomize(O){let b=_(this,U,et).call(this),w=O&&typeof O=="object"&&Number.isFinite(O.seed)?Math.abs(Math.trunc(O.seed))>>>0:c(),Y=0,z=0;if(O!=null&&([Y,z]=t(i(O))),e.tts_randomize(b,w,Y,z)<0)throw new Error(a());return s()}registerVoice(O,b){let w=_(this,U,et).call(this);if(typeof O!="string"||!O.trim())throw new Error("voice name must be a non-empty string");let Y=i({name:O,voice:b===void 0?this.settings:b}),[z,ae]=t(Y);if(e.tts_register_voice(w,z,ae)<0)throw new Error(a());return s()}voices(){let O=_(this,U,et).call(this);if(e.tts_list_voices(O)<0)throw new Error(a());return s()}setGender(O){let b=_(this,U,et).call(this),[w,Y]=t(String(O));if(e.tts_set_gender(b,w,Y)<0)throw new Error(a())}get gender(){return this.settings.gender}get settings(){let O=_(this,U,et).call(this);if(e.tts_get_settings(O)<0)throw new Error(a());return s()}get sampleRate(){return l.sampleRate}speak(O){let b=_(this,U,et).call(this),[w,Y]=t(String(O));if(e.tts_speak(b,w,Y)<0)throw new Error(a());return o()}speakWav(O){let b=_(this,U,et).call(this),[w,Y]=t(String(O));if(e.tts_speak_wav(b,w,Y)<0)throw new Error(a());return r()}speakScript(O){let b=_(this,U,et).call(this),w=typeof O=="string"?O:Array.isArray(O)?i({__cues:O}):null;if(w===null)throw new Error("speakScript expects a script string or an array of cue objects");let[Y,z]=t(w);if(e.tts_speak_script(b,Y,z)<0)throw new Error(a());return o()}speakScriptWav(O){let b=_(this,U,et).call(this),w=typeof O=="string"?O:Array.isArray(O)?i({__cues:O}):null;if(w===null)throw new Error("speakScriptWav expects a script string or an array of cue objects");let[Y,z]=t(w);if(e.tts_speak_script_wav(b,Y,z)<0)throw new Error(a());return r()}sound(O,b){return this.speakScript(_(this,U,es).call(this,O,b))}soundWav(O,b){return this.speakScriptWav(_(this,U,es).call(this,O,b))}sing(O,b,w){let Y=_(this,U,et).call(this),[z,ae]=t(_(this,U,ts).call(this,O,b,w));if(e.tts_sing(Y,z,ae)<0)throw new Error(a());return o()}singWav(O,b,w){let Y=_(this,U,et).call(this),[z,ae]=t(_(this,U,ts).call(this,O,b,w));if(e.tts_sing_wav(Y,z,ae)<0)throw new Error(a());return r()}singChorus(O){let b=_(this,U,et).call(this),[w,Y]=t(_(this,U,as).call(this,O));if(e.tts_sing_chorus(b,w,Y)<0)throw new Error(a());return o()}singChorusWav(O){let b=_(this,U,et).call(this),[w,Y]=t(_(this,U,as).call(this,O));if(e.tts_sing_chorus_wav(b,w,Y)<0)throw new Error(a());return r()}async play(O,b){let w=/\[[a-zA-Z_/]/.test(String(O))?this.speakScript(String(O)):this.speak(String(O));return d(w,b)}async playScript(O,b){return d(this.speakScript(O),b)}async playSound(O,b,w){return d(this.sound(O,b),w)}async playSong(O,b,w,Y){return d(this.sing(O,b,w),Y)}async playChorus(O,b){return d(this.singChorus(O),b)}stream(O){let b=_(this,U,et).call(this),[w,Y]=t(String(O)),z=e.tts_stream_new(b,w,Y);if(z<0)throw new Error(a());let ae=s(),v=n(e.tts_visemes_ptr,e.tts_visemes_len);return new f(z,ae,v)}phonemize(O){let b=_(this,U,et).call(this),[w,Y]=t(String(O));if(e.tts_phonemize(b,w,Y)<0)throw new Error(a());return a()}arpabet(O){let b=_(this,U,et).call(this),[w,Y]=t(String(O));if(e.tts_arpabet(b,w,Y)<0)throw new Error(a());return a()}normalize(O){let b=_(this,U,et).call(this),[w,Y]=t(String(O));if(e.tts_normalize(b,w,Y)<0)throw new Error(a());return a()}addWord(O,b){let w=_(this,U,et).call(this),[Y,z]=t(`${O}	${b}`);if(e.tts_add_word(w,Y,z)<0)throw new Error(a())}loadDictionary(O){let b=_(this,U,et).call(this),[w,Y]=t(String(O)),z=e.tts_load_dictionary(b,w,Y);if(z<0)throw new Error(a());return z}loadOverlay(O){let b=_(this,U,et).call(this),w=O instanceof Uint8Array?O:new Uint8Array(O||[]);if(!w.length)throw new Error("overlay bytes cannot be empty");let Y=e.tts_alloc(w.length);new Uint8Array(e.memory.buffer,Y,w.length).set(w);let z=e.tts_load_overlay(b,Y,w.length);if(z<0)throw new Error(a());return z===0?"male":z===1?"female":"any"}clearOverlay(){let O=_(this,U,et).call(this);if(e.tts_clear_overlay(O)<0)throw new Error(a())}setOverlayStrength(O){let b=_(this,U,et).call(this),w=O==null?-1:Number(O);if(!Number.isFinite(w))throw new Error("overlay strength must be a finite number");if(e.tts_set_overlay_strength(b,w)<0)throw new Error(a())}hasOverlay(){let O=_(this,U,et).call(this);return e.tts_has_overlay(O)!==0}free(){ot(this,C)&&(p&&p.unregister(this),e.tts_drop(ot(this,C)),Ha(this,C,0))}}C=new WeakMap,U=new WeakSet,et=function(){if(!ot(this,C))throw new Error("TTS instance has been freed");return ot(this,C)},es=function(O,b){if(typeof O!="string"||!O.trim())throw new Error('sound expects the name of a vocal sound, e.g. "laugh"');let w={sound:O};return b&&typeof b=="object"&&(b.intensity!==void 0&&(w.intensity=b.intensity),b.length!==void 0&&(w.length=b.length),b.durationMs!==void 0&&(w.durationMs=b.durationMs)),[w]},ts=function(O,b,w){if(typeof O=="string"){if(b===void 0&&w===void 0)return O;let Y={notes:O};return b!==void 0&&String(b).trim()!==""?Y.lyrics=String(b):(delete Y.notes,Y.score=O),w!==void 0&&(Y.bpm=w),i(Y)}if(O&&typeof O=="object"&&!Array.isArray(O)){let Y={...O};return b!==void 0&&Y.lyrics===void 0&&(Y.lyrics=b),w!==void 0&&Y.bpm===void 0&&(Y.bpm=w),i(Y)}throw new Error("sing expects a score string or an options object { bpm, notes, lyrics, \u2026 }")},as=function(O){if(typeof O=="string")return O;if(Array.isArray(O))return i({parts:O});if(O&&typeof O=="object")return i(O);throw new Error("singChorus expects a chorus score string or `{ bpm, parts: [...] }`")};function E(k,O=l.sampleRate){let b=k instanceof Float32Array?k:Float32Array.from(k||[]),w=b.length?e.tts_alloc_f32(b.length):0;return b.length&&new Float32Array(e.memory.buffer,w,b.length).set(b),e.tts_encode_wav(w,b.length,Math.max(1e3,Math.floor(Number(O)||l.sampleRate))),r()}return{TTS:g,SpeechStream:f,encodeWav:E}}var ri="1.7.0";var tn=typeof document>"u"?null:document.currentScript,os=globalThis.__BOT_COMPUTER_AUTO_CONFIG__,ns=globalThis.__BOT_COMPUTER_EMBEDDED_WASM_GZ__,li=globalThis.__BOT_COMPUTER_EMBEDDED_NEURAL_GZ__;os&&delete globalThis.__BOT_COMPUTER_AUTO_CONFIG__;ns&&delete globalThis.__BOT_COMPUTER_EMBEDDED_WASM_GZ__;li&&delete globalThis.__BOT_COMPUTER_EMBEDDED_NEURAL_GZ__;var $a={version:ri,mount(e={}){if(!ns&&!e.wasmUrl&&tn?.src){let t=new URL(tn.src),a=/\/embed\/[^/]+$/.test(t.pathname)?"../vendor/tts/tts.wasm?v=1.7.0":"./tts.wasm";e={...e,wasmUrl:new URL(a,t).href}}return ni(e,{bindTTSFn:si,embeddedWasmGzBase64:ns,embeddedNeuralGzBase64:li})}};Object.assign($a,{AIMLEngine:ja,AVATAR_PRESETS:Ss,AVATAR_ACTIONS:Is,STARTER_AIML_PACKS:Zo,BASE_AIML_XML:yo,BOT_FACTS:Qo,VOICE_SOUND_TAGS:Jn,PERSONALITIES:ka,randomPersona:fr,randomBotName:gr,personaGreeting:Bo,parseSpeechCues:Oo});var ci=globalThis.BotComputer?.runtimes||Object.create(null);$a.runtimes=ci;ci["bot-embed.js"]=$a;globalThis.BotComputer=$a;function ii(){if(os)return $a.mount(os);if(!tn)return;let e=tn.dataset;if(e.nomount==="true"||e.manual==="true"||!["config","name","aiml","wasm","neural","voiceEngine","autostart","customize","renderMode","speech","chat"].some(a=>e[a]!==void 0))return;let t={};if(e.config)try{t=JSON.parse(e.config)}catch(a){console.warn("[bot.computer] Invalid JSON in data-config:",a)}for(let a of["name","role","company","greeting","position","size","renderMode","voiceEngine"])e[a]&&(t[a]=e[a]);return e.wasm&&(t.wasmUrl=e.wasm),e.neural&&(t.neuralUrl=e.neural),e.aiml&&(t.aimlUrl=e.aiml),e.customize!==void 0&&(t.allowVisitorCustomization=e.customize==="true"),e.chat!==void 0&&(t.chatEnabled=e.chat!=="false"),e.speech!==void 0&&(t.speechEnabled=e.speech!=="false"),e.autogreet!==void 0&&(t.autoGreet=e.autogreet==="true"),$a.mount(t)}typeof document<"u"&&(document.readyState==="loading"?document.addEventListener("DOMContentLoaded",ii,{once:!0}):ii());})();
