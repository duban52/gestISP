@extends('adminlte::page')

@section('title', 'Procesar Orden Técnica')

@section('content_header')
    <div class="d-flex justify-content-between align-items-center flex-wrap">
        <h1 class="mb-0">
            <i class="fas fa-cogs mr-2"></i>Orden {{ $technicalOrder->id }}
        </h1>
        {{-- En el telefono el boton pasa a ocupar el ancho completo,
             debajo del titulo: en una fila los dos no caben. --}}
        <div class="acciones-movil">
            <a href="{{ route('technicals_orders.my_technical_orders') }}" class="btn btn-secondary">
                <i class="fas fa-arrow-left"></i> Volver
            </a>
        </div>
    </div>
@endsection

@section('content')
    @if(session('error'))
        <div class="alert alert-danger alert-dismissible">
            <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
            <i class="fas fa-exclamation-triangle mr-1"></i> {{ session('error') }}
        </div>
    @endif

    @if($errors->any())
        <div class="alert alert-danger alert-dismissible">
            <button type="button" class="close" data-dismiss="alert" aria-hidden="true">&times;</button>
            @foreach($errors->all() as $error)
                <div><i class="fas fa-exclamation-triangle mr-1"></i> {{ $error }}</div>
            @endforeach
        </div>
    @endif

    {{-- ============================================================
         Orden devuelta por el supervisor

         Va arriba del todo y no dentro del detalle: es lo primero que
         el técnico tiene que leer, porque cambia lo que va a hacer.
         ============================================================ --}}
    @php
        $motivoDevolucion = $technicalOrder->returnReason();
    @endphp

    @if($motivoDevolucion)
        <div class="alert alert-warning">
            <h5 class="mb-1"><i class="fas fa-undo mr-1"></i> Esta orden se le devolvió para corregir</h5>
            <p class="mb-1"><strong>Motivo:</strong> {{ $motivoDevolucion }}</p>
            <small class="text-muted">
                Revisado por
                {{ trim(($technicalOrder->lastVerification()?->verifiedByUser?->name ?? '')
                    . ' ' . ($technicalOrder->lastVerification()?->verifiedByUser?->last_name ?? '')) ?: 'un supervisor' }}
                el {{ $technicalOrder->lastVerification()?->created_at?->format('Y-m-d H:i') }}.
                @if($technicalOrder->hasClosingLocation())
                    Se conserva la ubicación del primer cierre; no hace falta que vuelva al sitio solo por eso.
                @endif
            </small>
        </div>
    @endif

    <div class="row">
        {{-- ============================================================
             Columna izquierda: información de la orden y el cliente
             ============================================================ --}}
        <div class="card p-3 mt-1 col-12 col-md-6 toque">
            <h3>Datos del cliente</h3>
            <p><strong>Número de contrato:</strong> {{ $technicalOrder->contract?->numero_visible ?: '—' }}</p>
            <p><strong>Identificación del cliente:</strong> {{ $technicalOrder->contract?->client?->identity_number ?: '—' }}</p>
            <p><strong>Nombre y apellido:</strong>
                {{ $technicalOrder->contract?->client?->fullName() ?: '—' }}
            </p>
            <p><strong>Teléfonos:</strong>
                {{ $technicalOrder->contract?->client?->number_phone ?: '—' }}{{ $technicalOrder->contract?->client?->aditional_phone ? ', ' . $technicalOrder->contract?->client->aditional_phone : '' }}
            </p>
            <hr>
            <h3>Residencia</h3>
            <p><strong>Barrio:</strong> {{ $technicalOrder->contract?->neighborhood ?: '—' }}</p>
            <p><strong>Dirección:</strong> {{ $technicalOrder->contract?->address }}</p>

            {{-- ============================================================
                 Dónde queda el servicio

                 En barrios sin nomenclatura y en zona rural la dirección
                 escrita no lleva a ninguna parte: el punto en el mapa sí.
                 ============================================================ --}}
            @if($technicalOrder->contract?->isGeolocated())
                @php
                    // Los parámetros se arman aquí y no dentro de la directiva
                    // include: Blade corta su argumento en el primer paréntesis
                    // que cree de cierre sin contar los corchetes.
                    $parametrosMapaVivienda = [
                        'mapId' => 'mapaViviendaOrden',
                        'height' => '260px',
                        'markers' => [[
                            'lat' => $technicalOrder->contract?->latitude,
                            'lng' => $technicalOrder->contract?->longitude,
                            'title' => 'Vivienda del cliente',
                            'icon' => 'fa-home',
                            'color' => 'primary',
                        ]],
                    ];
                @endphp

                @include('gestisp.partials.location-map', $parametrosMapaVivienda)

                <a class="btn btn-sm btn-outline-primary mt-2"
                   target="_blank" rel="noopener"
                   href="https://www.google.com/maps/dir/?api=1&destination={{ $technicalOrder->contract?->latitude }},{{ $technicalOrder->contract?->longitude }}">
                    <i class="fas fa-directions"></i> Cómo llegar
                </a>
            @else
                <div class="alert alert-warning py-2 small mb-0">
                    <i class="fas fa-exclamation-triangle"></i>
                    Este servicio no está ubicado en el mapa. Si va al sitio, pida que lo
                    georreferencien desde la ficha del contrato.
                </div>
            @endif

            {{-- ============================================================
                 A qué caja conectar

                 Solo aparece en instalaciones y traslados, que son las
                 órdenes que estrenan acometida. Es una SUGERENCIA por
                 distancia en línea recta: entre la casa y la caja puede
                 haber una avenida sin cruce, así que decide el técnico.
                 ============================================================ --}}
            @if($napSuggestions->isNotEmpty())
                <hr>
                <h3>Cajas NAP cercanas</h3>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered mb-1">
                        <thead class="thead-light">
                        <tr>
                            <th>Caja</th>
                            <th>Distancia</th>
                            <th>Libres</th>
                            <th>Puerto sugerido</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($napSuggestions as $sugerencia)
                            <tr @class(['table-success' => $loop->first && $sugerencia->hasRoom()])>
                                <td>
                                    <strong>{{ $sugerencia->napBox->etiqueta }}</strong>
                                    @if($sugerencia->napBox->zone)
                                        <br><small class="text-muted">{{ $sugerencia->napBox->zone->name }}</small>
                                    @endif
                                </td>
                                <td>{{ $sugerencia->humanDistance() }}</td>
                                <td>{{ $sugerencia->freePorts }} / {{ $sugerencia->napBox->capacity }}</td>
                                <td>
                                    @if($sugerencia->hasRoom())
                                        <span class="badge badge-success">
                                            Puerto {{ $sugerencia->nextFreePort->number }}
                                        </span>
                                    @else
                                        <span class="badge badge-danger">Sin cupo</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <small class="text-muted">
                    Distancia en línea recta.
                    Es solo una sugerencia: la caja y el puerto donde queda el servicio
                    se eligen abajo, al cerrar la orden.
                </small>
            @endif

            <hr>
            <h3>Datos de la orden</h3>
            <p><strong>Tipo de orden:</strong> {{ $technicalOrder->type }}</p>
            <p>
                <strong>Detalle de orden:</strong> {{ $technicalOrder->detail }}
                @if($requiresMaterial)
                    <span class="badge badge-warning ml-1">Requiere material</span>
                @endif
            </p>
            <p><strong>Comentario inicial:</strong> {{ $technicalOrder->initial_comment ?? '—' }}</p>
            <p>
                <strong>Creada el:</strong> {{ $technicalOrder->created_at?->format('Y-m-d H:i') ?? 'N/A' }}
                <strong>Por:</strong>
                {{ $technicalOrder->createdBy->name ?? 'Sistema' }}
                {{ $technicalOrder->createdBy->last_name ?? '' }}
            </p>
        </div>

        {{-- ============================================================
             Columna derecha: formulario de procesamiento
             ============================================================ --}}
        <div class="card mt-1 p-3 col-12 col-md-6 toque">
            <h3>Procesamiento de orden</h3>
            <form action="{{ route('technicals_orders.process', $technicalOrder->id) }}" method="post"
                  enctype="multipart/form-data" id="process-order-form"
                  data-requires-material="{{ $requiresMaterial ? '1' : '0' }}"
                  data-has-signature="{{ $technicalOrder->client_signature ? '1' : '0' }}">
                @csrf
                <div class="form-group">
                    <label for="observations_technical">Comentario del técnico</label>
                    <textarea class="form-control" name="observations_technical"
                              id="observations_technical" required>{{ old('observations_technical') }}</textarea>
                </div>
                <div class="form-group">
                    <label for="client_observation">Comentario del usuario</label>
                    <textarea class="form-control" name="client_observation"
                              id="client_observation" required>{{ old('client_observation') }}</textarea>
                </div>
                <div class="form-group">
                    <label for="solution">Solución aplicada</label>
                    <textarea class="form-control" name="solution"
                              id="solution" required>{{ old('solution') }}</textarea>
                </div>
                {{-- ============================================================
                 Traslado: a qué caja queda conectado ahora

                 Es la única clase de orden que mueve el servicio de una
                 caja a otra, y el único que sabe a cuál es quien está
                 allí. Antes esto se registraba después en la oficina y
                 se perdía por el camino: la ocupación de las cajas
                 dejaba de coincidir con la realidad justo en las
                 órdenes que la cambian.
                 ============================================================ --}}
                @if($technicalOrder->asignaCajaNap())
                    @php
                        // Solo puertos libres, más el que ya ocupa este
                        // contrato: al reabrir una orden devuelta su propio
                        // puerto ya figura ocupado y desaparecería de la
                        // lista, dejando al técnico sin poder confirmarlo.
                        $puertoActual = $technicalOrder->contract?->nap_port_id;

                        $cajasParaSelect = $napBoxes->map(fn ($caja) => [
                            'id' => $caja->id,
                            'texto' => $caja->etiqueta
                                . ($caja->zone ? ' — ' . $caja->zone->name : '')
                                . ' (' . $caja->puertosDisponibles() . ' libres)',
                            'puertos' => $caja->ports
                                ->filter(fn ($p) => $p->estaDisponible() || $p->id === $puertoActual)
                                ->map(fn ($p) => ['id' => $p->id, 'numero' => $p->number])
                                ->values(),
                        ])->values();

                        // Qué puerto llega elegido. Una orden devuelta
                        // o una instalación que ya tenía puerto: el suyo.
                        // Si no, el siguiente libre de la caja cercana
                        // con cupo. En un traslado nuevo el puerto actual
                        // NO sirve: es el de la casa de la que se mudó.
                        $puertoSugerido = $napSuggestions->first(fn ($s) => $s->hasRoom())?->nextFreePort?->id;
                        $puertoPreseleccionado = $puertoActual
                            && (!$technicalOrder->esTraslado() || $technicalOrder->verifications->isNotEmpty())
                            ? $puertoActual
                            : $puertoSugerido;
                    @endphp

                    <script>
                        // Las cajas con sus puertos libres. Va aqui y no en
                        // una llamada aparte porque el tecnico puede estar
                        // en la calle con mala senal: si el listado
                        // dependiera de una peticion, no podria cerrar.
                        window.cajasNap = {!! $cajasParaSelect->toJson() !!};
                        window.napPuertoPreseleccionado = {{ $puertoPreseleccionado ? (int) $puertoPreseleccionado : 'null' }};
                    </script>

                    <div class="card border-primary mb-3">
                        <div class="card-header bg-primary text-white py-2">
                            <i class="fas fa-project-diagram mr-1"></i>
                            Caja NAP donde queda el servicio
                        </div>
                        <div class="card-body">
                            @if($technicalOrder->contract?->napPort)
                                <p class="mb-2 small text-muted">
                                    Antes estaba en
                                    <strong>{{ $technicalOrder->contract?->napPort->napBox->etiqueta }}</strong>,
                                    puerto {{ $technicalOrder->contract?->napPort->number }}.
                                </p>
                            @endif

                            @if($cajasParaSelect->isEmpty())
                                <div class="alert alert-warning py-2 mb-0">
                                    <i class="fas fa-exclamation-triangle"></i>
                                    No hay cajas NAP registradas en esta sucursal. Marque abajo
                                    que no se pudo registrar y explique por qué.
                                </div>
                            @endif

                            <div class="form-row" id="bloqueNapTraslado">
                                <div class="form-group col-md-7">
                                    <label>Caja <span class="text-danger">*</span></label>
                                    <select class="form-control" id="trasladoNapBox">
                                        <option value="">Seleccione la caja</option>
                                    </select>
                                </div>
                                <div class="form-group col-md-5">
                                    <label>Puerto <span class="text-danger">*</span></label>
                                    <select class="form-control" name="nap_port_id" id="trasladoNapPort" disabled>
                                        <option value="">—</option>
                                    </select>
                                </div>
                            </div>

                            <div class="custom-control custom-checkbox mb-2">
                                <input type="checkbox" class="custom-control-input"
                                       id="napNoRegistrada" name="nap_no_registrada" value="1">
                                <label class="custom-control-label" for="napNoRegistrada">
                                    La caja no está registrada en el sistema
                                </label>
                            </div>

                            <div class="form-group mb-0 d-none" id="bloqueNapMotivo">
                                <label>¿Por qué? <span class="text-danger">*</span></label>
                                <input type="text" name="nap_motivo" class="form-control"
                                       maxlength="200"
                                       placeholder="Ej.: caja nueva sin documentar en la esquina de la 20 con 15">
                                <small class="form-text text-muted">
                                    Queda en la trazabilidad para que oficina la registre.
                                </small>
                            </div>

                            @error('nap_port_id')
                                <div class="text-danger small mt-2">{{ $message }}</div>
                            @enderror
                            @error('nap_motivo')
                                <div class="text-danger small mt-2">{{ $message }}</div>
                            @enderror
                        </div>
                    </div>
                @endif

                <div class="form-group">
                    <label for="images">Selecciona imágenes (evidencia):</label>
                    <input class="form-control-file" type="file" name="images[]" id="images"
                           multiple accept="image/*">
                </div>

                {{-- Materiales -------------------------------------------------- --}}
                <div class="d-flex justify-content-between align-items-center mt-3 mb-2">
                    <label class="mb-0 font-weight-bold">Materiales utilizados</label>
                    <button type="button" class="btn btn-primary btn-sm" id="open-modal-btn">
                        <i class="fas fa-plus"></i> Agregar Material
                    </button>
                </div>

                {{-- ============================================================
                     DE QUÉ ALMACÉN SALE EL MATERIAL.

                     Un técnico puede tener varios —la furgoneta y un stock
                     aparte, por ejemplo—. Antes el sistema elegía el más
                     antiguo, o sea adivinaba: enseñaba las existencias de uno
                     sin que nadie hubiera decidido cuál, y descontaba de ahí.

                     Con uno solo no se pregunta: sería una pregunta con una
                     única respuesta posible. Se manda igual en un campo oculto
                     para que el servidor reciba siempre lo mismo.
                     ============================================================ --}}
                @if($almacenes->count() > 1)
                    <div class="form-group">
                        <label for="warehouse_id" class="font-weight-bold">
                            Almacén del que sale el material <span class="text-danger">*</span>
                        </label>
                        <select name="warehouse_id" id="warehouse_id" class="form-control" required>
                            @foreach($almacenes as $almacen)
                                <option value="{{ $almacen->id }}" @selected(old('warehouse_id') == $almacen->id)>
                                    {{ $almacen->description }}
                                </option>
                            @endforeach
                        </select>
                        <small class="form-text text-muted">
                            Al cambiarlo cambian los materiales disponibles. Si ya agregó
                            material, revíselo: lo agregado sale del almacén que estaba elegido.
                        </small>
                    </div>
                @elseif($almacenes->count() === 1)
                    <input type="hidden" name="warehouse_id" value="{{ $almacenes->first()->id }}">
                    <p class="text-muted small mb-2">
                        <i class="fas fa-warehouse mr-1"></i>
                        El material sale de <strong>{{ $almacenes->first()->description }}</strong>.
                    </p>
                @else
                    {{-- Sin almacén la orden no se puede procesar con material:
                         mejor decirlo aquí que dejar que lo descubra al enviar. --}}
                    <div class="alert alert-warning py-2 px-3 small mb-2">
                        <i class="fas fa-exclamation-triangle mr-1"></i>
                        El técnico asignado no tiene almacén propio, así que no hay de dónde
                        descontar material. Pida que le creen uno en <strong>Almacenes</strong>
                        y se lo asignen.
                    </div>
                @endif

                @if($requiresMaterial)
                    <div class="alert alert-info py-2 px-3 small mb-2">
                        <i class="fas fa-info-circle mr-1"></i>
                        Esta orden de <strong>instalación</strong> requiere registrar el material y
                        los equipos instalados antes de procesarla.
                    </div>
                @endif

                {{-- Materiales reportados (filas dinámicas de order_process.js) --}}
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle" id="materials-table">
                        <thead class="thead-light">
                        <tr>
                            <th>Material</th>
                            <th class="text-center" style="width: 90px;">Cantidad</th>
                            <th>Unidad</th>
                            <th>Números de Serie</th>
                            <th class="text-center" style="width: 70px;">Acciones</th>
                        </tr>
                        </thead>
                        <tbody>
                        {{-- Fila vacía inicial (la gestiona el JS) --}}
                        <tr id="no-materials-row">
                            <td colspan="5" class="text-center text-muted py-3">
                                <i class="fas fa-box-open mr-1"></i> Aún no se ha agregado material
                            </td>
                        </tr>
                        </tbody>
                    </table>
                </div>

                {{-- ============================================================
                     Ubicación del cierre

                     Se toma sola al abrir la pantalla: pedirle al técnico
                     que pulse un botón más garantizaría que la mitad de las
                     órdenes llegaran sin punto.

                     NO bloquea el cierre. Un permiso denegado, un equipo sin
                     GPS o un sótano sin señal no pueden impedir cerrar un
                     trabajo que ya está hecho; en su lugar se guarda el
                     motivo, que es lo que distingue "no se pudo" de "no se
                     quiso" cuando alguien revise.
                     ============================================================ --}}
                <div class="form-group mt-3">
                    @if($technicalOrder->hasClosingLocation())
                        {{-- La orden ya se cerró una vez: se conserva AQUEL punto.
                             Volver a tomarlo ahora diría dónde está el técnico
                             mientras corrige un texto, no dónde hizo el trabajo. --}}
                        <label class="mb-1 font-weight-bold">Ubicación del cierre</label>
                        <div class="alert alert-info py-2 px-3 small mb-0">
                            <i class="fas fa-map-marker-alt mr-1"></i>
                            Ya quedó registrada la ubicación del primer cierre
                            @if($technicalOrder->closing_located_at)
                                ({{ $technicalOrder->closing_located_at->format('Y-m-d H:i') }})
                            @endif
                            y no se vuelve a tomar.
                        </div>
                    @else
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="mb-0 font-weight-bold">Ubicación del cierre</label>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="retry-location-btn">
                                <i class="fas fa-crosshairs mr-1"></i> Tomar ubicación
                            </button>
                        </div>
                        {{-- Estado inicial SIN spinner a propósito: si el JS no
                             llegara a ejecutarse, un spinner eterno haría creer
                             que se está buscando la posición. Así se ve que no
                             ha empezado. --}}
                        <div id="closing-location-status" class="alert alert-secondary py-2 px-3 small mb-0">
                            <i class="fas fa-map-marker-alt mr-1"></i> Sin tomar todavía.
                        </div>

                        <input type="hidden" name="closing_latitude" id="closing-latitude">
                        <input type="hidden" name="closing_longitude" id="closing-longitude">
                        <input type="hidden" name="closing_accuracy_m" id="closing-accuracy">
                        <input type="hidden" name="closing_location_error" id="closing-location-error">

                        {{-- ====================================================
                             ¿Dónde queda el predio del cliente?

                             Solo aparece en INSTALACIÓN y TRASLADO, y solo si
                             el contrato no tiene punto todavía. En esos dos
                             trabajos el técnico está en la vivienda, que es la
                             única ocasión en que alguien está allí con un
                             teléfono capaz de dar coordenadas.

                             Se PREGUNTA, no se asume. El técnico puede estar
                             cerrando desde la calle, desde el carro o al
                             volver a la oficina, y guardar su posición como la
                             de la casa del cliente sería peor que no guardar
                             nada: un punto equivocado no se nota, porque se
                             usa para sugerir la caja NAP más cercana y para
                             comprobar que las órdenes se cierran donde está el
                             servicio — y las dos cosas empiezan a mentir en
                             silencio.

                             Por eso «No definirla» es lo preseleccionado: no
                             hacer nada es el comportamiento de siempre, y
                             ubicar mal es peor que no ubicar.
                             ==================================================== --}}
                        @if($technicalOrder->puedeUbicarElPredio())
                            <div class="card border-primary mt-3 mb-0">
                                <div class="card-header bg-light py-2">
                                    <strong><i class="fas fa-home mr-1"></i> Ubicación del predio del cliente</strong>
                                    <small class="d-block text-muted">
                                        Este contrato todavía no está ubicado en el mapa.
                                    </small>
                                </div>

                                <div class="card-body py-2">
                                    <div class="custom-control custom-radio mb-2">
                                        <input type="radio" class="custom-control-input" id="predio-no"
                                               name="ubicacion_predio" value="no" checked>
                                        <label class="custom-control-label" for="predio-no">
                                            No definirla ahora
                                        </label>
                                    </div>

                                    {{-- Deshabilitado de salida: lo habilita el JS
                                         cuando de verdad se obtuvo un punto. Ofrecer
                                         «usar la ubicación del cierre» cuando el GPS
                                         falló solo sirve para que alguien lo elija y
                                         no pase nada. --}}
                                    <div class="custom-control custom-radio mb-2">
                                        <input type="radio" class="custom-control-input" id="predio-cierre"
                                               name="ubicacion_predio" value="cierre" disabled>
                                        <label class="custom-control-label" for="predio-cierre">
                                            Usar la ubicación del cierre
                                            <small class="text-muted d-block" id="predio-cierre-ayuda">
                                                Disponible cuando se haya tomado la ubicación.
                                            </small>
                                        </label>
                                    </div>

                                    <div class="custom-control custom-radio mb-2">
                                        <input type="radio" class="custom-control-input" id="predio-mapa"
                                               name="ubicacion_predio" value="mapa">
                                        <label class="custom-control-label" for="predio-mapa">
                                            Marcarla en el mapa
                                            <small class="text-muted d-block">
                                                Para cuando el GPS no acierta o se cierra la orden desde otro sitio.
                                            </small>
                                        </label>
                                    </div>

                                    {{-- `collapse` y no un display:none propio: partials/leaflet-script
                                         escucha `shown.bs.collapse` y es ahí donde crea el
                                         mapa. Un mapa nacido en un contenedor oculto se dibuja
                                         en una caja de cero píxeles y aparece gris. --}}
                                    <div class="collapse" id="predio-mapa-bloque">
                                        @include('gestisp.partials.location-picker', [
                                            'mapId' => 'mapaPredioOrden',
                                            'latitude' => old('predio_latitude'),
                                            'longitude' => old('predio_longitude'),
                                            'latitudeName' => 'predio_latitude',
                                            'longitudeName' => 'predio_longitude',
                                            'sourceName' => false,
                                            'height' => '280px',
                                            'allowClear' => true,
                                            'busqueda' => collect([
                                                $technicalOrder->contract?->address,
                                                $technicalOrder->contract?->neighborhood,
                                                $technicalOrder->contract?->municipality,
                                            ])->filter()->implode(', '),
                                            'help' => 'Toque el mapa sobre la vivienda del cliente, o arrastre el marcador para ajustarlo.',
                                        ])
                                    </div>
                                </div>
                            </div>
                        @endif
                    @endif
                </div>

                {{-- Firma del cliente -------------------------------------- --}}
                <div class="form-group mt-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="mb-0 font-weight-bold">
                            Firma del cliente
                            @unless($technicalOrder->client_signature)
                                <span class="text-danger">*</span>
                            @endunless
                        </label>
                        <button type="button" class="btn btn-outline-secondary btn-sm" id="clear-signature-btn">
                            <i class="fas fa-eraser mr-1"></i> Borrar
                        </button>
                    </div>

                    @if($technicalOrder->client_signature)
                        {{-- Orden devuelta: la firma del cliente ya está tomada
                             de cuando estaba delante. Volver a pedirla dejaría al
                             técnico sin poder corregir desde la oficina, o le
                             empujaría a firmar él, que es lo contrario de lo que
                             la firma sirve. --}}
                        <div class="alert alert-info py-2 px-3 small mb-2">
                            <i class="fas fa-signature mr-1"></i>
                            Ya está guardada la firma del primer cierre. Solo firme de nuevo
                            si volvió al sitio y el cliente puede hacerlo.
                        </div>
                        <img src="{{ asset($technicalOrder->client_signature) }}"
                             alt="Firma registrada"
                             style="max-width: 260px; width: 100%; border: 1px solid #dee2e6; border-radius: 6px; background: #fff;"
                             class="mb-2">
                    @endif

                    <small class="form-text text-muted mb-2">
                        Pida al cliente que firme con el dedo o un lápiz táctil.
                    </small>
                    <div id="signature-wrapper">
                        <canvas id="signature-pad"></canvas>
                    </div>
                    {{-- La imagen (Data URL) la rellena order_process.js al enviar --}}
                    <input type="hidden" name="client_signature" id="client-signature-input">
                </div>

                <button type="submit" class="btn btn-success mt-2">
                    <i class="fas fa-check mr-1"></i> Procesar orden
                </button>
            </form>
        </div>
    </div>

    {{-- ============================================================
         Modal para agregar material

         Cada opción trae la disponibilidad y los seriales incrustados
         (data-*), así el modal no depende de ninguna llamada AJAX.
         ============================================================ --}}
    <div class="modal fade modal-movil" id="materialModal" tabindex="-1" aria-labelledby="materialModalLabel"
         aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title" id="materialModalLabel">
                        <i class="fas fa-box mr-1"></i> Agregar Material
                    </h5>
                    <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label>Material</label>
                        {{-- Las existencias de TODOS los almacenes del técnico,
                             incrustadas. El modal reconstruye las opciones al
                             cambiar de almacén; no se piden por AJAX porque el
                             técnico no tiene permisos sobre los endpoints de
                             movimientos — esa llamada ya falló una vez y dejó
                             la disponibilidad en cero con un falso «excede el
                             stock». --}}
                        <script type="application/json" id="materiales-por-almacen">@json($materialesPorAlmacen)</script>

                        <select id="modal-material-select" class="form-control material-select" required>
                            <option value="">Seleccione un material</option>
                            @foreach ($materials as $material)
                                <option value="{{ $material->id }}"
                                        data-is-equipment="{{ $material->is_equipment ? '1' : '0' }}"
                                        data-name="{{ $material->name }}"
                                        data-available="{{ $material->total_quantity }}"
                                        {{-- La unidad viene del MATERIAL: ya no se
                                             pregunta. Aqui ademas nunca se guardo
                                             (`technical_order_materials` no tiene la
                                             columna), asi que era tramite puro en un
                                             formulario que se rellena de pie, en casa
                                             del cliente. --}}
                                        data-unit="{{ $material->unit_of_measurement }}"
                                        data-serials='@json($material->serial_numbers)'>
                                    {{ $material->name }} (Disp: {{ $material->total_quantity }})
                                </option>
                            @endforeach
                        </select>
                        <small id="available-quantity-text" class="form-text text-muted" style="display: none;">
                            Disponible en tu almacén:
                            <span class="badge badge-info" id="available-quantity">0</span>
                        </small>
                    </div>

                    {{-- Consumibles: cantidad manual. La unidad se ENSEÑA
                         al lado, para que el tecnico sepa contra que esta
                         contando; no es un campo. --}}
                    <div class="form-group" id="modal-quantity-group">
                        <label>Cantidad</label>
                        <div class="input-group">
                            <input type="number" id="modal-quantity" class="form-control quantity-input" min="1" value="1">
                            <div class="input-group-append">
                                <span class="input-group-text" id="modal-unit-label">—</span>
                            </div>
                        </div>
                    </div>

                    {{-- Equipos: selección de seriales (la cantidad la
                         determina cuántos seriales se marquen) --}}
                    <div class="form-group" id="modal-serial-numbers-container" style="display:none;">
                        <label for="serial-number-select">Números de Serie a instalar</label>
                        <select id="serial-number-select" class="form-control" multiple>
                            {{-- Opciones incrustadas desde data-serials --}}
                        </select>
                        <small class="form-text text-muted">
                            La cantidad se calcula según los seriales seleccionados.
                        </small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">
                        <i class="fas fa-times mr-1"></i> Cerrar
                    </button>
                    <button type="button" class="btn btn-primary" id="add-material-modal-btn">
                        <i class="fas fa-plus mr-1"></i> Agregar
                    </button>
                </div>
            </div>
        </div>
    </div>
@endsection

@section('css')
    <link rel="stylesheet" href="{{ asset('css/gestisp-movil.css') }}">
    @include('gestisp.partials.leaflet-styles')
    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/@ttskch/select2-bootstrap4-theme@1.5.2/dist/select2-bootstrap4.min.css" rel="stylesheet" />
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <style>
        /* El desplegable del modal debe quedar por encima del backdrop */
        .select2-container { z-index: 1060; }
        #materials-table td, #materials-table th { vertical-align: middle; }
        .serial-badge {
            display: inline-block;
            background: #e9f2ff;
            color: #0b57d0;
            border: 1px solid #b6d4fe;
            border-radius: 12px;
            padding: 1px 8px;
            margin: 1px 2px;
            font-size: .78rem;
        }
        /* Diálogos SweetAlert con los botones de Bootstrap del sistema */
        .swal2-popup .swal2-styled.swal2-confirm { font-weight: 500; }
        /* Pad de firma: lienzo táctil */
        #signature-wrapper {
            border: 1px dashed #adb5bd;
            border-radius: 6px;
            background: #fff;
            touch-action: none; /* evita el scroll al firmar en móvil */
        }
        #signature-pad {
            display: block;
            width: 100%;
            height: 180px;
        }
    </style>
@endsection

@section('js')
    @include('gestisp.partials.leaflet-script')
    <script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://cdn.jsdelivr.net/npm/signature_pad@4.1.7/dist/signature_pad.umd.min.js"></script>

    {{-- CORRECCIÓN: la versión anterior cargaba
         /resources/js/technical_orders/order_process.js — esa ruta
         no existe en el navegador (resources/ no es pública) y falla
         en producción. Con Vite el archivo se compila y versiona. --}}
    @vite('resources/js/technical_orders/order_process.js')

    {{-- ============================================================
         ¿Llegó el script de esta pantalla?

         POR QUÉ HACE FALTA VIGILARLO
         ----------------------------
         `public/build` NO va en git (está en .gitignore): se compila
         al desplegar. Si ese paso se olvida, el servidor sigue
         sirviendo el paquete ANTERIOR. La página se ve perfecta —el
         HTML sí viaja por git— pero el JS que la anima es viejo: no
         toma la ubicación, no agrega material, y no aparece ningún
         error. Es un fallo mudo, y encima solo lo sufre el técnico en
         la calle, que no tiene cómo reportarlo más que diciendo "no me
         funciona".

         Este bloque va SUELTO en la vista, no en el paquete: tiene que
         seguir funcionando justo cuando el paquete es el que falla.
         ============================================================ --}}
    <script>
        setTimeout(function () {
            if (window.gestispOrderScriptLoaded) {
                return;
            }

            var aviso = document.createElement('div');
            aviso.className = 'alert alert-danger';
            aviso.innerHTML = '<i class="fas fa-exclamation-triangle mr-1"></i> ' +
                '<strong>No se cargó el script de esta pantalla.</strong> ' +
                'No se podrá tomar la ubicación ni agregar material. ' +
                'Avise a soporte: hay que recompilar los recursos del sistema en el servidor.';

            var contenedor = document.querySelector('.content-wrapper .content') || document.body;
            contenedor.insertBefore(aviso, contenedor.firstChild);

            // Y se corrige el mensaje de la ubicación, que si no se
            // quedaría diciendo que está buscando algo que nadie busca.
            var estado = document.getElementById('closing-location-status');

            if (estado) {
                estado.className = 'alert alert-danger py-2 px-3 small mb-0';
                estado.innerHTML = '<i class="fas fa-exclamation-triangle mr-1"></i> ' +
                    'No se cargó el script de la pantalla: no se puede tomar la ubicación.';
            }

            console.error('GestISP · no se ejecutó order_process.js (¿recursos sin recompilar en el servidor?)');
        }, 5000);
    </script>

    {{-- ============================================================
         Traslado: caja y puerto donde queda el servicio
         ============================================================ --}}
    <script>
        (function () {
            const selCaja = document.getElementById('trasladoNapBox');

            // Solo existe en instalaciones y traslados
            if (!selCaja) {
                return;
            }

            const selPuerto = document.getElementById('trasladoNapPort');
            const casilla = document.getElementById('napNoRegistrada');
            const bloqueMotivo = document.getElementById('bloqueNapMotivo');
            const cajas = window.cajasNap || [];

            cajas.forEach(function (caja) {
                const opcion = document.createElement('option');
                opcion.value = caja.id;
                opcion.textContent = caja.texto;
                // Una caja sin puertos libres se muestra pero no se
                // elige: saber que existe y esta llena es informacion.
                opcion.disabled = caja.puertos.length === 0;
                selCaja.appendChild(opcion);
            });

            function pintarPuertos(idCaja, seleccionar) {
                const caja = cajas.find(c => String(c.id) === String(idCaja));

                selPuerto.innerHTML = '<option value="">—</option>';
                selPuerto.disabled = !caja;

                if (!caja) {
                    return;
                }

                caja.puertos.forEach(function (p) {
                    const opcion = document.createElement('option');
                    opcion.value = p.id;
                    opcion.textContent = 'Puerto ' + p.numero;
                    opcion.selected = String(p.id) === String(seleccionar);
                    selPuerto.appendChild(opcion);
                });
            }

            // Llega elegido el puerto sugerido (o el suyo, en una orden
            // devuelta): el técnico solo confirma, o cambia si en la
            // calle ve que es otra caja.
            const elegido = window.napPuertoPreseleccionado;
            const suya = elegido && cajas.find(c =>
                c.puertos.some(p => String(p.id) === String(elegido)));

            if (suya) {
                selCaja.value = suya.id;
                pintarPuertos(suya.id, elegido);
            }

            // Buscador en los dos selects. Select2 avisa los cambios
            // por jQuery: un addEventListener nativo no se enteraría.
            const opciones = {
                theme: 'bootstrap4',
                width: '100%',
                language: { noResults: () => 'Ninguna coincide' },
            };

            $(selCaja).select2(opciones).on('change', function () {
                pintarPuertos(this.value, null);
                $(selPuerto).trigger('change.select2');
            });
            $(selPuerto).select2(opciones);

            // "La caja no esta registrada": se apagan los selects y se
            // pide el motivo. Los selects se DESHABILITAN para que el
            // navegador no mande un nap_port_id a medio elegir junto
            // con la casilla, que es una contradiccion.
            casilla.addEventListener('change', function () {
                const sinCaja = this.checked;

                bloqueMotivo.classList.toggle('d-none', !sinCaja);
                selCaja.disabled = sinCaja;
                selPuerto.disabled = sinCaja || !selCaja.value;

                if (sinCaja) {
                    selCaja.value = '';
                    selPuerto.innerHTML = '<option value="">—</option>';
                }

                $(selCaja).trigger('change.select2');
                $(selPuerto).trigger('change.select2');
            });
        })();
    </script>

@endsection
