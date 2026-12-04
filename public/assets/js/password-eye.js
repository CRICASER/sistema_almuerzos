/* ==========================================================================
   OJO INTERACTIVO DE CONTRASEÑA (SVG + CSS + JS)
   Proyecto: Sistema de Almuerzos Subsidiados SENA
   --------------------------------------------------------------------------
   Componente reutilizable y sin dependencias externas (CSP 'self').
   - Envuelve cada <input type=password> en .pwd-field-wrap.
   - Inyecta un botón .btn-toggle-pwd con un SVG vectorial inline.
   - Estado oculto: la pupila sigue la longitud del texto y el párpado
     superior parpadea periódicamente (animación CSS).
   - Estado visible: .is-peeking-away hace que la pupila mire de lado/arriba
     y el párpado descienda cubriendo el ojo; aria-pressed pasa a "true".
   - Área táctil de 44 x 44 px definida en assets/css/estilos.css.
   ========================================================================== */
(function () {
  'use strict';

  var CONTADOR_CLIP = 0;
  var MAX_LECTURA = 20;
  var DESPLAZAMIENTO_MAXIMO = 3.2;

  // Contorno almendrado compartido por el clipPath, el trazo y el párpado.
  var CONTORNO_OJO = 'M1.6 12C1.6 12 5.4 5.6 12 5.6C18.6 5.6 22.4 12 22.4 12'
    + 'C22.4 12 18.6 18.4 12 18.4C5.4 18.4 1.6 12 1.6 12Z';

  /**
   * Construye el SVG del ojo con un id de clip único por instancia.
   * @param {string} idClip Identificador del clipPath.
   * @returns {string} Marcado SVG.
   */
  function iconoOjo(idClip) {
    return '<svg class="pwd-eye-svg" viewBox="0 0 24 24" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">'
      + '<defs>'
      + '<clipPath id="' + idClip + '">'
      + '<path d="' + CONTORNO_OJO + '"/>'
      + '</clipPath>'
      + '</defs>'
      + '<path class="pwd-eye-outline" d="' + CONTORNO_OJO + '" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>'
      + '<g clip-path="url(#' + idClip + ')">'
      + '<circle class="pwd-eye-ball" cx="12" cy="12" r="5.6" fill="currentColor" fill-opacity="0.1"/>'
      + '<g class="pwd-eye-pupil">'
      + '<circle cx="12" cy="12" r="3.1" fill="currentColor"/>'
      + '<circle class="pwd-eye-glint" cx="13.35" cy="10.75" r="0.95" fill="#FFFFFF"/>'
      + '</g>'
      + '<path class="pwd-eye-lid" d="M-1 -3H25V9.4C25 9.4 19.4 12.6 12 12.6C4.6 12.6 -1 9.4 -1 9.4Z" fill="currentColor"/>'
      + '</g>'
      + '</svg>';
  }

  /**
   * Crea el botón accesible que alterna la visibilidad de la contraseña.
   * @param {string} idClip Identificador del clipPath del SVG.
   * @returns {HTMLButtonElement} Botón listo para insertarse.
   */
  function crearBoton(idClip) {
    var boton = document.createElement('button');
    boton.type = 'button';
    boton.className = 'btn-toggle-pwd';
    boton.setAttribute('aria-label', 'Mostrar u ocultar contraseña');
    boton.setAttribute('aria-pressed', 'false');
    boton.setAttribute('title', 'Mostrar u ocultar contraseña');
    boton.innerHTML = iconoOjo(idClip);
    return boton;
  }

  /**
   * Desplaza la pupila de forma proporcional a la longitud del texto.
   * Escribe variables CSS que la hoja de estilos consume en el transform.
   * @param {HTMLInputElement} input Campo de contraseña.
   * @param {SVGElement} icono SVG del ojo.
   */
  function sincronizarPupila(input, icono) {
    if (!icono) {
      return;
    }

    var largo = input.value.length;
    var proporcion = Math.min(largo, MAX_LECTURA) / MAX_LECTURA;
    var desplazamiento = proporcion * DESPLAZAMIENTO_MAXIMO;

    icono.style.setProperty('--pwd-pupil-x', desplazamiento.toFixed(2) + 'px');
    icono.style.setProperty('--pwd-pupil-y', largo > 0 ? '-0.5px' : '0px');
  }

  /**
   * Alterna entre type=password y type=text sin perder el foco ni el cursor,
   * y sincroniza el estado visual y de accesibilidad del botón.
   * @param {HTMLInputElement} input Campo de contraseña.
   * @param {HTMLButtonElement} boton Botón del ojo.
   * @param {HTMLElement} contenedor Wrapper .pwd-field-wrap.
   * @param {SVGElement} icono SVG del ojo.
   */
  function alternarVisibilidad(input, boton, contenedor, icono) {
    var seMuestra = input.type === 'password';

    input.type = seMuestra ? 'text' : 'password';
    boton.setAttribute('aria-pressed', seMuestra ? 'true' : 'false');
    contenedor.classList.toggle('is-peeking-away', seMuestra);

    if (seMuestra) {
      icono.style.setProperty('--pwd-pupil-x', '0px');
      icono.style.setProperty('--pwd-pupil-y', '0px');
    } else {
      sincronizarPupila(input, icono);
    }

    input.focus({ preventScroll: true });

    var fin = input.value.length;
    if (typeof input.setSelectionRange === 'function') {
      try {
        input.setSelectionRange(fin, fin);
      } catch (error) {
        // Algunos navegadores restringen la selección en campos de texto.
      }
    }
  }

  /**
   * Prepara un campo de contraseña: wrapper, botón, SVG y escuchas.
   * @param {HTMLInputElement} input Campo de contraseña.
   */
  function prepararCampo(input) {
    if (!(input instanceof HTMLInputElement) || input.dataset.pwdEyeListo === '1') {
      return;
    }

    var contenedor = input.closest('.pwd-field-wrap');
    var boton = contenedor ? contenedor.querySelector('.btn-toggle-pwd') : null;

    if (!contenedor) {
      contenedor = document.createElement('div');
      contenedor.className = 'pwd-field-wrap';
      input.parentNode.insertBefore(contenedor, input);
      contenedor.appendChild(input);
    }

    if (!boton) {
      CONTADOR_CLIP += 1;
      boton = crearBoton('pwdEyeClip' + CONTADOR_CLIP);
      contenedor.appendChild(boton);
    }

    var icono = boton.querySelector('.pwd-eye-svg');
    input.dataset.pwdEyeListo = '1';

    input.addEventListener('input', function () {
      sincronizarPupila(input, icono);
    });

    input.addEventListener('focus', function () {
      sincronizarPupila(input, icono);
    });

    input.addEventListener('blur', function () {
      if (input.value.length === 0) {
        icono.style.setProperty('--pwd-pupil-x', '0px');
        icono.style.setProperty('--pwd-pupil-y', '0px');
      }
    });

    // Evita que el botón robe el foco antes de ejecutar el clic.
    boton.addEventListener('mousedown', function (evento) {
      evento.preventDefault();
    });

    boton.addEventListener('click', function () {
      alternarVisibilidad(input, boton, contenedor, icono);
    });

    sincronizarPupila(input, icono);
  }

  /**
   * Inicializa el componente sobre todos los campos de contraseña del ámbito.
   * @param {Document|HTMLElement} [raiz] Ámbito de búsqueda.
   */
  function inicializar(raiz) {
    var ambito = raiz && typeof raiz.querySelectorAll === 'function' ? raiz : document;
    var campos = ambito.querySelectorAll('input[type="password"]');

    for (var i = 0; i < campos.length; i += 1) {
      prepararCampo(campos[i]);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      inicializar(document);
    });
  } else {
    inicializar(document);
  }

  // API pública mínima para vistas que inyecten campos de forma dinámica.
  window.inicializarOjosPassword = function (raiz) {
    inicializar(raiz || document);
  };
})();
