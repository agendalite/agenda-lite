(() => {
  // litecal-admin-modality: inject modality selects into schedule day rows.
  // Uses a separate script handle so Pro does not dequeue it.
  const data       = window.lcAdminModality || {};
  const modalities = data.modalities || {};
  const labels     = data.labels || {
    presencial: 'Presencial',
    virtual:    'Virtual',
    mixto:      'Mixto (cliente elige)',
  };

  function injectModalitySelect( dayRow ) {
    if ( dayRow.querySelector( '[data-lc-day-modality]' ) ) {
      return; // Already rendered by Free PHP — skip.
    }
    const dayInput = dayRow.querySelector( 'input[name^="day_enabled["]' );
    if ( ! dayInput ) return;
    const match = dayInput.name.match( /\[(\d+)\]/ );
    if ( ! match ) return;
    const dayNum    = match[1];
    const currentVal = String( modalities[dayNum] || 'presencial' );

    const wrap = document.createElement( 'div' );
    wrap.className = 'lc-day-modality';
    wrap.setAttribute( 'data-lc-day-modality-wrap', '' );

    const select = document.createElement( 'select' );
    select.className = 'lc-modality-select';
    select.name      = 'modality[' + dayNum + ']';
    select.setAttribute( 'data-lc-day-modality', '' );

    Object.entries( labels ).forEach( ( [ val, label ] ) => {
      const option    = document.createElement( 'option' );
      option.value    = val;
      option.textContent = label;
      if ( val === currentVal ) option.selected = true;
      select.appendChild( option );
    } );

    // Disable when day toggle is off.
    const toggle = dayRow.querySelector( '[data-lc-day-toggle]' );
    if ( toggle && ! toggle.checked ) {
      select.disabled = true;
      wrap.classList.add( 'is-disabled' );
    }
    if ( toggle ) {
      toggle.addEventListener( 'change', () => {
        select.disabled = ! toggle.checked;
        wrap.classList.toggle( 'is-disabled', ! toggle.checked );
      } );
    }

    wrap.appendChild( select );

    const timesWrap = dayRow.querySelector( '[data-lc-day-times]' );
    if ( timesWrap ) {
      timesWrap.appendChild( wrap );
    } else {
      dayRow.appendChild( wrap );
    }
  }

  function init() {
    document.querySelectorAll( '[data-lc-day-row]' ).forEach( injectModalitySelect );
  }

  if ( document.readyState === 'loading' ) {
    document.addEventListener( 'DOMContentLoaded', init );
  } else {
    init();
  }
})();
