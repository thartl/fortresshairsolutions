import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
    new URL( '../../includes/native-blocks/src/quick-form/view.js', import.meta.url ),
    'utf8'
);

class FakeClassList {
  constructor() {
    this.values = new Set();
  }

  add( name ) {
    this.values.add( name );
  }

  remove( name ) {
    this.values.delete( name );
  }
}

class FakeElement {
  constructor( options = {} ) {
    this.attributes = new Map();
    this.children = [];
    this.classList = new FakeClassList();
    this.dataset = options.dataset || {};
    this.id = options.id || '';
    this.labels = options.labels || [];
    this.textContent = options.textContent || '';
    this.value = options.value || '';

    if ( this.id ) {
      this.attributes.set( 'id', this.id );
    }
  }

  appendChild( child ) {
    this.children.push( child );
    return child;
  }

  getAttribute( name ) {
    return this.attributes.get( name ) || '';
  }

  hasAttribute( name ) {
    return this.attributes.has( name );
  }

  insertBefore( child ) {
    this.children.unshift( child );
    return child;
  }

  removeAttribute( name ) {
    this.attributes.delete( name );
  }

  setAttribute( name, value ) {
    this.attributes.set( name, String( value ) );
  }
}

class FakeInput extends FakeElement {
  constructor( name, value = '' ) {
    super( {value} );
    this.name = name;
  }

  getAttribute( name ) {
    if ( name === 'name' ) {
      return this.name;
    }

    if ( name === 'type' ) {
      return this.type || '';
    }

    return super.getAttribute( name );
  }
}

class FakeButton extends FakeElement {
  querySelector( selector ) {
    if ( selector === '.pwire-quick-form__spinner' ) {
      return this.children.find( ( child ) => child.className === 'pwire-quick-form__spinner' ) || null;
    }

    return null;
  }
}

class FakeForm extends FakeElement {
  constructor( options = {} ) {
    super( {
      id: 'pwire-quick-form-runtime-id',
      dataset: {
        restUrl: 'https://example.test/wp-json/pwire/v1/quick-form/submit',
        statusId: 'quick-form-status',
        errorsId: 'quick-form-errors',
        confirmationMessage: 'Thanks',
      },
    } );

    this.button = new FakeButton();
    this.listeners = {};
    this.nativeSubmitCount = 0;
    this.quickInputs = options.quickInputs || [];
    this.namedInputs = {
      pwire_block_uid: new FakeInput( 'pwire_block_uid', options.blockUid || 'quick-form-block-uid' ),
      pwire_delta_ms: new FakeInput( 'pwire_delta_ms' ),
      pwire_loaded_at: new FakeInput( 'pwire_loaded_at' ),
    };
  }

  addEventListener( name, callback ) {
    this.listeners[name] = callback;
  }

  removeEventListener( name, callback ) {
    if ( this.listeners[name] === callback ) {
      delete this.listeners[name];
    }
  }

  querySelector( selector ) {
	if ( selector === 'button[type="submit"]' ) {
      return this.button;
    }

    const inputName = selector.match( /^input\[name="([^"]+)"\]$/ )?.[1];
    if ( inputName ) {
      return this.namedInputs[inputName] || null;
    }

    if ( selector === '[aria-invalid="true"]' ) {
      return this.quickInputs.find( ( input ) => input.getAttribute( 'aria-invalid' ) === 'true' ) || null;
    }

    return null;
  }

  querySelectorAll( selector ) {
    if ( selector === '.pwire-quick-form__input' ) {
      return this.quickInputs;
    }

    if (
      selector === '[aria-invalid="true"]' ||
      selector === '[data-pwire-validation="postal_code"]' ||
      selector === '[data-pwire-validation="currency"]'
    ) {
      return [];
    }

    return [];
  }

  submit() {
    this.nativeSubmitCount += 1;
  }
}

function loadHarness( options = {} ) {
  const form = options.form || new FakeForm( options );
  const status = new FakeElement( {id: 'quick-form-status'} );
  const errors = new FakeElement( {id: 'quick-form-errors'} );
  const tracks = [];
  const trackAttempts = [];
  const fetchResponses = options.fetchResponses || [
    {success: true, is_spam: false, message: 'Accepted'},
  ];
  const zaraz = options.zarazAvailable === false ? undefined : {
    async track( eventName, payload ) {
      trackAttempts.push( {eventName, payload} );
      if ( options.trackError ) {
        throw options.trackError;
      }

      tracks.push( {
        eventName,
        payload,
        thisValue: this,
      } );
    },
  };

  const document = {
    readyState: 'complete',
    addEventListener() {},
    createElement() {
      return new FakeElement();
    },
    getElementById( id ) {
      return {
        'quick-form-status': status,
        'quick-form-errors': errors,
      }[id] || null;
    },
    querySelectorAll( selector ) {
      if (
        selector === '.pwire-quick-form__form' ||
        selector === '.pwire-quick-form__form[data-rest-url]'
      ) {
        return [form];
      }

      return [];
    },
  };

  const context = {
    document,
    fetch: async () => {
      if ( options.fetchError ) {
        throw options.fetchError;
      }

      const response = fetchResponses.shift();
      return {
        ok: options.responseOk !== false,
        json: async () => response,
      };
    },
    FormData: class FormData {
      constructor( submittedForm ) {
        this.form = submittedForm;
      }
    },
    setTimeout,
    URL,
    window: {
      dataLayer: [],
      document,
      location: {
        href: 'https://example.test/contact/',
        origin: 'https://example.test',
      },
      zaraz,
    },
  };
  context.window.window = context.window;

  vm.createContext( context );
  vm.runInContext( source, context );

  return {
    context,
    form,
    status,
    trackAttempts,
    tracks,
  };
}

async function submitForm( form ) {
  const event = {
    defaultPrevented: false,
    preventDefault() {
      this.defaultPrevented = true;
    },
  };

  await form.listeners.submit( event );

  return event;
}

test( 'quick form tracks accepted submissions with native Zaraz only', async () => {
  const {context, form, tracks} = loadHarness();

  assert.equal( tracks.length, 0 );

  const event = await submitForm( form );

  assert.equal( event.defaultPrevented, true );
  assert.deepEqual( JSON.parse( JSON.stringify( tracks.map( ( track ) => ( {
    eventName: track.eventName,
    payload: track.payload,
  } ) ) ) ), [
    {
      eventName: 'quick_form_submit_success',
      payload: {
        form_type: 'quick_form',
        form_id: 'quick-form-block-uid',
      },
    },
  ] );
  assert.equal( tracks[0].thisValue, context.window.zaraz );
  assert.deepEqual( context.window.dataLayer, [] );
  assert.equal( form.nativeSubmitCount, 0 );
} );

test( 'quick form does not track rejected submissions', async () => {
  const {context, form, tracks} = loadHarness( {
    fetchResponses: [
      {success: false, message: 'Please check the form and try again.'},
    ],
  } );

  const event = await submitForm( form );

  assert.equal( event.defaultPrevented, true );
  assert.deepEqual( tracks, [] );
  assert.deepEqual( context.window.dataLayer, [] );
  assert.equal( form.nativeSubmitCount, 0 );
} );

test( 'quick form does not resubmit when Zaraz tracking rejects', async () => {
  const {form, status, trackAttempts, tracks} = loadHarness( {
    trackError: new Error( 'Zaraz unavailable' ),
  } );

  const event = await submitForm( form );

  assert.equal( event.defaultPrevented, true );
  assert.equal( trackAttempts.length, 1 );
  assert.deepEqual( tracks, [] );
  assert.equal( form.nativeSubmitCount, 0 );
  assert.equal( form.hasAttribute( 'hidden' ), true );
  assert.equal( status.textContent, 'Thanks' );
} );

test( 'quick form does not resubmit when Zaraz is unavailable', async () => {
  const {form, trackAttempts, tracks} = loadHarness( {
    zarazAvailable: false,
  } );

  const event = await submitForm( form );

  assert.equal( event.defaultPrevented, true );
  assert.deepEqual( trackAttempts, [] );
  assert.deepEqual( tracks, [] );
  assert.equal( form.nativeSubmitCount, 0 );
  assert.equal( form.hasAttribute( 'hidden' ), true );
} );

test( 'quick form does not track or resubmit accepted spam', async () => {
  const {form, trackAttempts, tracks} = loadHarness( {
    fetchResponses: [
      {success: true, is_spam: true, message: 'Accepted'},
    ],
  } );

  const event = await submitForm( form );

  assert.equal( event.defaultPrevented, true );
  assert.deepEqual( trackAttempts, [] );
  assert.deepEqual( tracks, [] );
  assert.equal( form.nativeSubmitCount, 0 );
} );

test( 'quick form falls back once when the REST request rejects', async () => {
  const {form, trackAttempts, tracks} = loadHarness( {
    fetchError: new Error( 'Network error' ),
  } );

  const event = await submitForm( form );

  assert.equal( event.defaultPrevented, true );
  assert.deepEqual( trackAttempts, [] );
  assert.deepEqual( tracks, [] );
  assert.equal( form.nativeSubmitCount, 1 );
  assert.equal( form.listeners.submit, undefined );
} );

test( 'quick form falls back once for a malformed REST response', async () => {
  const {form, trackAttempts, tracks} = loadHarness( {
    fetchResponses: [{}],
  } );

  const event = await submitForm( form );

  assert.equal( event.defaultPrevented, true );
  assert.deepEqual( trackAttempts, [] );
  assert.deepEqual( tracks, [] );
  assert.equal( form.nativeSubmitCount, 1 );
  assert.equal( form.listeners.submit, undefined );
} );
