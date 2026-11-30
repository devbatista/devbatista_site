/**
 * DevBatista — pesquisa de MVP da ferramenta de gestão para MEI (/pesquisa-mei).
 *
 * Valida no navegador (as mesmas regras de api/pesquisa.php), manda as
 * respostas em JSON com a origem da visita (UTM) e mostra o agradecimento.
 */
(function () {
  'use strict';

  const form = document.getElementById('survey-form');
  if (!form) return;

  const ENDPOINT = '/api/pesquisa.php';
  const TRACKING_STORAGE_KEY = 'devbatista:tracking'; // o mesmo de js/lead-quiz.js
  const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];
  const CLICK_ID_KEYS = ['fbclid', 'gclid', 'gbraid', 'wbraid', 'msclkid', 'ttclid', 'twclid', 'li_fat_id'];
  const startedAt = Date.now();

  const feedback = document.getElementById('survey-feedback');
  const submitButton = form.querySelector('button[type="submit"]');
  const thanks = document.getElementById('survey-thanks');
  const painSelect = form.querySelector('#pain');
  const painOtherWrap = document.getElementById('pain-other-wrap');

  // A origem vem da URL desta visita; sem UTM na URL, usa o que o
  // lead-quiz.js guardou na sessão.
  function readTracking() {
    const params = new URLSearchParams(window.location.search);
    const tracking = {};
    let fromUrl = false;

    UTM_KEYS.concat(CLICK_ID_KEYS).forEach((key) => {
      const value = (params.get(key) || '').trim();
      if (value) {
        tracking[key] = value.slice(0, 255);
        fromUrl = true;
      }
    });

    if (!fromUrl) {
      try {
        const stored = JSON.parse(window.sessionStorage.getItem(TRACKING_STORAGE_KEY) || '{}') || {};
        Object.keys(stored).forEach((key) => {
          if (stored[key]) tracking[key] = String(stored[key]).slice(0, 255);
        });
      } catch (error) {
        /* storage indisponível: segue sem */
      }
    } else {
      tracking.landing_page = (window.location.pathname + window.location.search).slice(0, 255);
      tracking.referrer = (document.referrer || '').slice(0, 255);
    }

    tracking.page = window.location.pathname;
    return tracking;
  }

  function digits(value) {
    let only = String(value || '').replace(/\D+/g, '');
    if (only.length > 11 && only.indexOf('55') === 0) only = only.slice(2);
    return only.slice(0, 11);
  }

  function value(name) {
    const field = form.elements.namedItem(name);
    return field ? String(field.value || '').trim() : '';
  }

  function validate(data) {
    const errors = {};
    if (data.name.length < 2) errors.name = 'Informe seu nome.';

    const phone = digits(data.phone);
    if (phone.length < 10 || phone.length > 11) errors.phone = 'Informe o WhatsApp com DDD.';
    else if (Number(phone.slice(0, 2)) < 11) errors.phone = 'DDD inválido.';
    else if (phone.length === 11 && phone[2] !== '9') errors.phone = 'Número de celular inválido.';

    if (data.business.length < 2) errors.business = 'Conte qual é o seu ramo.';
    if (!data.size) errors.size = 'Selecione quantas pessoas trabalham com você.';
    if (!data.clients_control) errors.clients_control = 'Selecione como controla clientes e contatos.';
    if (!data.finance_control) errors.finance_control = 'Selecione como controla o financeiro.';
    if (!data.pain) errors.pain = 'Escolha o que mais dá dor de cabeça.';
    if (data.pain === 'outro' && data.pain_other.length < 2) errors.pain_other = 'Conte qual é a dor de cabeça.';
    if (!data.price) errors.price = 'Escolha uma faixa de valor.';
    if (!data.consent) errors.consent = 'Para enviar, é preciso concordar com a Política de Privacidade.';
    return errors;
  }

  function showErrors(errors) {
    form.querySelectorAll('[aria-invalid="true"]').forEach((el) => el.removeAttribute('aria-invalid'));
    form.querySelectorAll('.form-error').forEach((el) => { el.hidden = true; el.textContent = ''; });

    let first = null;
    Object.keys(errors).forEach((name) => {
      const field = form.elements.namedItem(name);
      const message = document.getElementById('erro-' + name);
      if (field && field.setAttribute) field.setAttribute('aria-invalid', 'true');
      if (message) { message.textContent = errors[name]; message.hidden = false; }
      if (!first && field && field.focus) first = field;
    });
    if (first) first.focus();
  }

  function setFeedback(text) {
    if (!feedback) return;
    feedback.textContent = text;
    feedback.hidden = !text;
  }

  if (painSelect && painOtherWrap) {
    const togglePainOther = () => { painOtherWrap.hidden = painSelect.value !== 'outro'; };
    painSelect.addEventListener('change', togglePainOther);
    togglePainOther();
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    setFeedback('');

    const consentField = form.elements.namedItem('consent');
    const trialField = form.elements.namedItem('wants_trial');
    const data = {
      name: value('name'),
      phone: value('phone'),
      business: value('business'),
      size: value('size'),
      clients_control: value('clients_control'),
      finance_control: value('finance_control'),
      pain: value('pain'),
      pain_other: value('pain_other'),
      price: value('price'),
      wants_trial: Boolean(trialField && trialField.checked),
      consent: Boolean(consentField && consentField.checked),
      website: value('website'),
    };

    const errors = validate(data);
    if (Object.keys(errors).length) {
      showErrors(errors);
      return;
    }
    showErrors({});

    if (submitButton) submitButton.disabled = true;
    setFeedback('Enviando suas respostas...');

    try {
      const response = await fetch(ENDPOINT, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          ...data,
          tracking: readTracking(),
          meta: { elapsed_ms: Date.now() - startedAt, page_url: window.location.href.slice(0, 255) },
        }),
      });
      const body = await response.json().catch(() => null);

      if (response.ok && body && body.ok) {
        form.hidden = true;
        if (thanks) {
          const trialNote = document.getElementById('survey-thanks-trial');
          if (trialNote) trialNote.hidden = !data.wants_trial;
          thanks.hidden = false;
          thanks.focus();
        }
        return;
      }

      if (response.status === 422 && body && body.error && body.error.fields) {
        showErrors(body.error.fields);
        setFeedback('Confira as respostas marcadas.');
      } else {
        setFeedback((body && body.error && body.error.message) || 'Não foi possível enviar agora. Tente novamente em instantes.');
      }
    } catch (error) {
      setFeedback('Não foi possível enviar agora. Confira sua conexão e tente novamente.');
    } finally {
      if (submitButton) submitButton.disabled = false;
    }
  });
})();
