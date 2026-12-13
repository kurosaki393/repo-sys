// نموذج التقرير: إظهار الحقول حسب النوع، صفوف الفريق والبنود، أقسام الجهة، أعطال "أخرى"، اقتراح البلاغات
(function () {
  const form = document.getElementById('report-form');
  if (!form) return;

  // إظهار الحقول حسب نوع التقرير
  const labels = { maintenance: 'وصف المشكلة *', inventory: 'ملاحظات الحصر *', site_visit: 'نص المحضر *' };
  function applyType() {
    const t = (form.querySelector('[name=report_type]:checked') || {}).value;
    form.querySelectorAll('.only-maintenance').forEach(e => e.classList.toggle('d-none', t !== 'maintenance'));
    form.querySelectorAll('.only-inventory').forEach(e => e.classList.toggle('d-none', t !== 'inventory'));
    document.getElementById('desc-label').textContent = labels[t] || 'الوصف *';
  }
  form.querySelectorAll('[name=report_type]').forEach(r => r.addEventListener('change', applyType));
  applyType();

  // نوع العطل "أخرى"
  const fault = document.getElementById('fault'), otherBox = document.getElementById('fault-other-box');
  function applyFault() { otherBox.classList.toggle('d-none', fault.value !== 'other'); }
  fault.addEventListener('change', applyFault); applyFault();

  // أقسام الجهة المختارة فقط
  const dept = document.getElementById('dept'), sec = document.getElementById('dept-section');
  function applyDept() {
    sec.querySelectorAll('option[data-dept]').forEach(o => { o.hidden = o.dataset.dept !== dept.value; });
    const sel = sec.selectedOptions[0];
    if (sel && sel.dataset.dept && sel.dataset.dept !== dept.value) sec.value = '';
  }
  dept.addEventListener('change', applyDept); applyDept();

  // إضافة وحذف الصفوف
  document.querySelectorAll('[data-add-row]').forEach(btn => btn.addEventListener('click', () => {
    const tbody = document.querySelector('#' + btn.dataset.addRow + ' tbody');
    const row = tbody.querySelector('[data-template]').cloneNode(true);
    row.removeAttribute('data-template'); row.classList.remove('d-none');
    row.querySelectorAll('input,select').forEach(e => { e.disabled = false; if (e.tagName === 'INPUT' && e.type !== 'number') e.value = ''; });
    tbody.insertBefore(row, tbody.querySelector('[data-template]'));
    row.querySelector('input').focus();
  }));
  form.addEventListener('click', e => {
    if (e.target.matches('[data-del-row]')) e.target.closest('tr').remove();
  });

  // اقتراح أرقام البلاغات الموجودة
  const tickets = document.getElementById('tickets'), list = document.getElementById('ticket-list');
  let timer;
  tickets.addEventListener('input', () => {
    clearTimeout(timer);
    const parts = tickets.value.split(/[\s,،;]+/), last = parts[parts.length - 1];
    if (last.length < 2) return;
    timer = setTimeout(async () => {
      const base = form.action.replace(/\/reports(\/\d+)?$/, '');
      const res = await fetch(base + '/tickets/search?q=' + encodeURIComponent(last));
      const rows = await res.json();
      const prefix = parts.slice(0, -1).join('، ');
      list.replaceChildren(...rows.map(r => {
        const o = document.createElement('option');
        o.value = (prefix ? prefix + '، ' : '') + r.ticket_no;
        o.textContent = r.subject || '';
        return o;
      }));
    }, 250);
  });
})();
