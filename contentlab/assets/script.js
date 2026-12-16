(() => {
  'use strict';
  const $ = (id) => document.getElementById(id);
  const form = $('bookingForm');
  if (!form) return;
  const hall = $('hallSelect'), date = $('bookingDate'), time = $('startTime'), duration = $('duration');
  const equipment = [...form.querySelectorAll('input[name="equipment[]"]')];
  const submit = $('submitBooking'), message = $('availabilityMessage');
  const rub = (value) => new Intl.NumberFormat('ru-RU', {style:'currency',currency:'RUB',maximumFractionDigits:0}).format(value);
  let chart = null;

  function calculate() {
    const option = hall.selectedOptions[0];
    const base = Number(option?.dataset.price || 0);
    const hours = Number(duration.value || 1);
    const selectedDate = date.value;
    const weekend = selectedDate ? [0,6].includes(new Date(`${selectedDate}T12:00:00`).getDay()) : false;
    const rental = base * hours * (weekend ? 1.2 : 1);
    let nightHours = 0;
    if (time.value) {
      const [h,m] = time.value.split(':').map(Number);
      const start = new Date(2000,0,1,h,m);
      for(let i=0;i<hours;i++){const hour=new Date(start.getTime()+i*3600000).getHours();if(hour>=21||hour<8)nightHours++;}
    }
    const night = nightHours * 300;
    const extras = equipment.filter(x=>x.checked).reduce((sum,x)=>sum+Number(x.dataset.cost),0);
    const discount = hours >= 4 ? rental * .10 : 0;
    const total = rental - discount + night + extras;
    $('totalPrice').textContent = base > 0 ? rub(total) : 'Уточняется';
    $('rentalPrice').textContent = rub(rental);
    $('nightPrice').textContent = rub(night);
    $('equipmentPrice').textContent = rub(extras);
    $('discountPrice').textContent = discount ? `− ${rub(discount)}` : rub(0);
    $('priceNote').textContent = `${weekend?'Выходной тариф +20%. ':''}${nightHours?`Ночных часов: ${nightHours}. `:''}${hours>=4?'Скидка 10% на аренду.':''}`;
    return {base,hours,weekend,rental,night,extras,discount,total};
  }

  function getIntervalState(slotStart, slotEnd, bookings) {
    for (const item of bookings || []) {
      const start = new Date(`${item.booking_date}T${item.start_time}`);
      let end = new Date(`${item.booking_date}T${item.end_time}`);
      if (end <= start) end.setDate(end.getDate()+1);
      if (slotStart < end && slotEnd > start) return item.status === 'confirmed' ? 'busy' : 'pending';
    }
    return 'free';
  }

  function renderSchedule(bookings) {
    const body = $('scheduleBody');
    if (!body || !date.value) return;
    body.innerHTML = '';

    // 14 часовых интервалов: с 08:00 до 22:00.
    for (let hour = 8; hour < 22; hour++) {
      const start = new Date(`${date.value}T${String(hour).padStart(2, '0')}:00:00`);
      const end = new Date(start.getTime() + 60 * 60 * 1000);
      const state = getIntervalState(start, end, bookings);
      const tile = document.createElement('div');
      const timeLabel = document.createElement('strong');
      const statusLabel = document.createElement('span');

      tile.className = `time-slot status-${state}`;
      tile.dataset.state = state;
      timeLabel.textContent = `${String(hour).padStart(2, '0')}:00`;
      statusLabel.textContent = state === 'free' ? 'Свободно' : state === 'pending' ? 'Ожидает' : 'Занято';
      tile.append(timeLabel, statusLabel);
      body.appendChild(tile);
    }
  }

  async function refreshSchedule() {
    if (!hall.value || !date.value) return;
    message.textContent='';submit.disabled=false;
    try {
      const url = new URL(window.CONTENTLAB?.scheduleUrl || 'index.php', window.location.href);
      url.searchParams.set('hall_id',hall.value);url.searchParams.set('date',date.value);url.searchParams.set('schedule_data','1');
      const response=await fetch(url,{headers:{'X-Requested-With':'XMLHttpRequest'}});
      // The regular page remains the source of schedule data on initial render.
      // For interactive changes, request the lightweight endpoint below.
      if(response.ok){
        const data=await response.json();
        renderSchedule(data.slots || []);
        if(window.Chart) updateChart(data.chart || []);
        checkAvailability(data.slots || []);
      } else throw new Error('schedule');
    } catch (_) {
      message.textContent='Не удалось обновить расписание. Обновите страницу перед отправкой заявки.';
      submit.disabled=true;
    }
  }

  function checkAvailability(bookings) {
    if(!date.value||!time.value||!duration.value||!hall.value){submit.disabled=true;return;}
    const start=new Date(`${date.value}T${time.value}:00`);
    const end=new Date(start.getTime()+Number(duration.value)*3600000);
    const conflict=(bookings||[]).some(item=>{
      const a=new Date(`${item.booking_date}T${item.start_time}`);let b=new Date(`${item.booking_date}T${item.end_time}`);if(b<=a)b.setDate(b.getDate()+1);
      return start<b&&end>a;
    });
    submit.disabled=conflict;
    message.textContent=conflict?'Выбранный интервал занят или ожидает подтверждения. Выберите другое время.':'';
  }

  function updateChart(data) {
    const canvas=$('scheduleChart');if(!canvas||!window.Chart)return;
    const labels=data.map(x=>x.hour);
    const values=data.map(x=>x.percent);
    if(chart)chart.destroy();
    chart=new Chart(canvas,{type:'bar',data:{labels,datasets:[{label:'Загруженность',data:values,backgroundColor:'#f47718',borderRadius:3,maxBarThickness:22}]},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:{grid:{color:'rgba(255,255,255,.06)'},ticks:{color:'#c7c0ba'}},y:{beginAtZero:true,max:100,ticks:{stepSize:25,color:'#c7c0ba',callback:v=>v+'%'},grid:{color:'rgba(255,255,255,.08)'}}}}});
  }

  // Initial chart from the server-rendered schedule. Chart is optional if CDN is unavailable.
  if(window.Chart){
    const initial=window.CONTENTLAB?.chart || [];
    const labels=initial.map(x=>x.hour);
    const values=initial.map(x=>x.percent);
    chart=new Chart($('scheduleChart'),{type:'bar',data:{labels,datasets:[{label:'Загруженность',data:values,backgroundColor:'#f47718',borderRadius:3,maxBarThickness:22}]},options:{responsive:true,maintainAspectRatio:false,plugins:{legend:{display:false}},scales:{x:{grid:{color:'rgba(255,255,255,.06)'},ticks:{color:'#c7c0ba'}},y:{beginAtZero:true,max:100,ticks:{stepSize:25,color:'#c7c0ba',callback:v=>v+'%'},grid:{color:'rgba(255,255,255,.08)'}}}}});
  }
  $('detailsToggle').addEventListener('click',()=>{const details=$('priceDetails');const open=details.hidden;details.hidden=!open;$('detailsToggle').setAttribute('aria-expanded',String(open));});
  form.addEventListener('input',()=>{calculate();});form.addEventListener('change',()=>{calculate();if(['hallSelect','bookingDate','startTime','duration'].includes(document.activeElement?.id))refreshSchedule();});
  $('scheduleHall').addEventListener('change',()=>{hall.value=$('scheduleHall').value;calculate();refreshSchedule();});
  $('scheduleDate').addEventListener('change',()=>{date.value=$('scheduleDate').value;calculate();refreshSchedule();});
  hall.addEventListener('change',()=>{$('scheduleHall').value=hall.value;calculate();refreshSchedule();});
  date.addEventListener('change',()=>{$('scheduleDate').value=date.value;calculate();refreshSchedule();});
  calculate();
  refreshSchedule();
})();