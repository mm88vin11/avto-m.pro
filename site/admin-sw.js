self.addEventListener('install',event=>event.waitUntil(self.skipWaiting()));
self.addEventListener('activate',event=>event.waitUntil(self.clients.claim()));

self.addEventListener('push',event=>{
  let msg={};
  try { msg=event.data?.json()||{}; } catch {}
  const options={
    icon:new URL('assets/icons/icon-192.png',self.registration.scope).href,
    silent:false,
    data:msg.url
  };
  if (msg.tag) { options.tag=msg.tag; options.renotify=true; }
  event.waitUntil(self.registration.showNotification(msg.title||'AVTO-M',options));
});
self.addEventListener('notificationclick',event=>{
  event.notification.close();
  const url=new URL(event.notification.data||'admin/leads',self.registration.scope);
  if (url.origin!==self.location.origin) return;
  event.waitUntil((async()=>{
    const windows=await self.clients.matchAll({type:'window',includeUncontrolled:true});
    const target=windows.find(client=>client.url===url.href);
    if (target) return target.focus();
    const admin=windows.find(client=>new URL(client.url).pathname.startsWith(new URL('admin/',self.registration.scope).pathname));
    if (admin) {
      const moved=await admin.navigate(url.href).catch(()=>null);
      if (moved) return moved.focus();
    }
    return self.clients.openWindow(url.href);
  })());
});
