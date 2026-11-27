 (function(){
 'use strict'; const cfg=window.adcSiteContent;if(!cfg)return;const t=(key,ar,en)=>cfg.copy?.[key]??(cfg.ar?ar:en);

 // Homepage microcopy is stored with the same tenant editorial record as the
 // section settings. Build these optional fields client-side so older installs
 // keep their existing server-rendered form and no PHP input limit is added.
 const homeFields=cfg.home_copy_fields||{},homeValues=cfg.home_copy_values||{};
 document.querySelectorAll('.adc-content-row').forEach(row=>{
  const status=row.querySelector('input[name^="home["][name$="[status]"]');if(!status)return;
  const match=status.name.match(/^home\[([^\]]+)\]/),section=match?.[1],fields=homeFields[section];if(!section||!fields)return;
  const target=row.querySelector('.adc-content-fields');if(!target)return;
  const group=document.createElement('div');group.className='adc-home-copy-fields';
  Object.entries(fields).forEach(([key,meta])=>{
   const field=meta?.[2]==='textarea'?'textarea':'input';
   const block=document.createElement('div');block.className='adc-home-copy-field';const label=document.createElement('span');label.textContent=cfg.ar?meta[0]:meta[1];block.append(label);
   ['ar','en'].forEach(lang=>{const el=document.createElement(field);el.name=`home[${section}][${key}_${lang}]`;el.value=homeValues?.[section]?.[`${key}_${lang}`]||'';el.lang=lang;el.dir=lang==='en'?'ltr':'rtl';el.placeholder=cfg.ar?`${meta[0]} · ${lang}`:`${meta[1]} · ${lang}`;if(field==='textarea')el.rows=3;block.append(el);});group.append(block);
  });
  if(group.children.length){target.append(group);}
 });

 document.querySelectorAll('input[name^="home["][name$="_ar]"],input[name^="home["][name$="_en]"],textarea[name^="home["]').forEach(field=>{
  const button=document.createElement('button');button.type='button';button.className='button button-small';button.textContent=t('insert_business_name','إدراج اسم المنشأة','Insert business name');
  button.addEventListener('click',()=>{field.focus();const start=field.selectionStart??field.value.length,end=field.selectionEnd??start;field.setRangeText('{site_name}',start,end,'end');field.dispatchEvent(new Event('input',{bubbles:true}));field.dispatchEvent(new Event('change',{bubbles:true}));});const label=field.closest('label'),wrapper=document.createElement('div');wrapper.className='adc-content-field';label.before(wrapper);wrapper.append(label,button);button.setAttribute('aria-label',button.textContent+' — '+(label.querySelector('span')?.textContent||''));
 });
 let serial=Date.now();
 const rows=document.querySelector('[data-content-rows]');
 document.querySelector('[data-content-add]')?.addEventListener('click',()=>{if(rows.children.length>=100){window.alert(t('max_entries','الحد الأقصى 100 عنصر.','Maximum 100 entries.'));return;} const html=document.querySelector('[data-content-template]').innerHTML.replaceAll('__INDEX__',String(serial++));rows.insertAdjacentHTML('beforeend',html);const row=rows.lastElementChild;row.scrollIntoView({behavior:'smooth',block:'center'});row.querySelector('input:not([type="hidden"])')?.focus();});
 function reorder(){rows?.querySelectorAll('.adc-content-row').forEach((row,i)=>{const order=row.querySelector('[name$="[order]"]');if(order)order.value=i;});}
 document.addEventListener('click',event=>{
  const row=event.target.closest('.adc-content-row');
  if(event.target.closest('[data-row-remove]')){row.remove();reorder();}
  if(event.target.closest('[data-row-up]')&&row.previousElementSibling){row.parentNode.insertBefore(row,row.previousElementSibling);reorder();}
  if(event.target.closest('[data-row-down]')&&row.nextElementSibling){row.parentNode.insertBefore(row.nextElementSibling,row);reorder();}
  const media=event.target.closest('.adc-content-media');
  if(event.target.closest('[data-media-clear]')){media.querySelector('input').value='0';media.querySelector('[data-image-preview]').replaceChildren();}
  if(event.target.closest('[data-media-pick]')){const picker=wp.media({title:t('choose_image','اختيار صورة','Choose image'),library:{type:'image'},multiple:false});picker.on('select',()=>{const image=picker.state().get('selection').first().toJSON();media.querySelector('input').value=image.id;const img=document.createElement('img');img.src=image.sizes?.thumbnail?.url||image.url;img.alt='';media.querySelector('[data-image-preview]').replaceChildren(img);});picker.open();}
 });
 document.addEventListener('input',event=>{const language=event.target.closest('.adc-content-language');if(language && event.target.type!=='checkbox'){const approval=language.querySelector('input[type="checkbox"]');approval.checked=false;}else if(event.target.matches('[name$="[source]"],[name$="[value]"],[name$="[reviewed_at]"],[name$="[rating]"],[name$="[consent]"]')){event.target.closest('.adc-content-row')?.querySelectorAll('.adc-content-language input[type="checkbox"]').forEach(box=>{box.checked=false;});}});
 const editorialForm=document.querySelector('input[name="translation_reviewed"]')?.closest('form'),editorialApproval=editorialForm?.querySelector('input[name="translation_reviewed"]');editorialForm?.querySelectorAll('[name="title_ar"],[name="content_ar"],[name="title_en"],[name="content_en"]').forEach(field=>field.addEventListener('input',()=>{if(editorialApproval)editorialApproval.checked=false;}));
 function payload(form){const result={};new FormData(form).forEach((value,name)=>{const keys=name.match(/[^\[\]]+/g);let target=result;keys.forEach((key,i)=>{if(i===keys.length-1){target[key]=value;}else{target=target[key]??(target[key]={});}});});if(result.rows)result.rows=Object.values(result.rows);return result;}
 document.querySelector('.adc-content-form')?.addEventListener('submit',async event=>{const form=event.currentTarget;if(form.querySelector('[name=operation]').value!=='save')return;event.preventDefault();const status=form.querySelector('[data-preview-status]'),button=form.querySelector('input[type=submit]');button.disabled=true;try{const response=await fetch(cfg.save,{method:'POST',headers:{'Content-Type':'application/json','X-WP-Nonce':cfg.nonce},body:JSON.stringify(payload(form))});const result=await response.json();if(!response.ok)throw new Error(result.message||t('save_failed','تعذر الحفظ.','Save failed.'));window.location.assign(result.url);}catch(error){status.textContent=error.message;button.disabled=false;}});
 document.querySelector('[data-content-preview]')?.addEventListener('click',async event=>{const button=event.currentTarget,form=button.closest('form'),status=form.querySelector('[data-preview-status]');const data=payload(form);data.lang=form.querySelector('[data-preview-lang]').value;button.disabled=true;const popup=window.open('about:blank','adc-content-preview');try{const response=await fetch(cfg.preview,{method:'POST',headers:{'Content-Type':'application/json','X-WP-Nonce':cfg.nonce},body:JSON.stringify(data)});const result=await response.json();if(!response.ok)throw new Error(result.message||t('preview_failed','تعذرت المعاينة.','Preview failed.'));if(popup)popup.location=result.url;else{const a=document.createElement('a');a.href=result.url;a.target='_blank';a.rel='noopener';a.textContent=t('open_preview','فتح المعاينة','Open preview');status.replaceChildren(a);return;}status.textContent=t('private_preview','المعاينة خاصة بحسابك وصالحة لعشر دقائق؛ لم يتم نشر التغييرات.','Private preview is valid for ten minutes; changes were not published.');}catch(error){popup?.close();status.textContent=error.message;}finally{button.disabled=false;}});
})();
