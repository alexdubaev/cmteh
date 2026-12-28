// One UUID per payload digest, without contact details. A readwrite transaction
// also serializes allocation and acknowledgement when Web Locks are unavailable.
export async function withAttempts(scope, operation) {
  const storeName = "attempts";
  let db;
  try {
    db = await new Promise((resolve, reject) => {
      const open = indexedDB.open("smtechno-requests", 1);
      open.onupgradeneeded = () => open.result.createObjectStore(storeName);
      open.onerror = () => reject(open.error);
      open.onsuccess = () => resolve(open.result);
    });
  } catch {
    // Some browsers allow localStorage but disable IndexedDB in private mode.
    const storageKey = "smtechno-attempts:" + scope;
    const update = () => {
      let attempts;
      try { attempts = new Map(JSON.parse(localStorage.getItem(storageKey) || "[]")); }
      catch { return operation(new Map(), false); }
      const result = operation(attempts, true);
      if (attempts.size) localStorage.setItem(storageKey, JSON.stringify([...attempts]));
      else localStorage.removeItem(storageKey);
      return result;
    };
    return navigator.locks ? navigator.locks.request(storageKey, update) : update();
  }
  return new Promise((resolve, reject) => {
    const tx = db.transaction(storeName, "readwrite");
    db.close();
    const store = tx.objectStore(storeName);
    const read = store.get(scope);
    let result;
    read.onsuccess = () => {
      const attempts = read.result ?? new Map();
      result = operation(attempts, true);
      if (attempts.size) store.put(attempts, scope);
      else store.delete(scope);
    };
    tx.oncomplete = () => resolve(result);
    tx.onabort = () => reject(tx.error);
  });
}
