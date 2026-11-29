@extends('adminlte::page')

@section('title', 'Detalles de contrato')
{{-- Departamento y municipio del modal de residencia. --}}
@section('plugins.Select2', true)

@section('content_header')
    <h4 class="text-center">DETALLES DEL CONTRATO</h4>
@endsection

@section('content')

    {{-- Los modales de esta ficha guardan y vuelven aquí. Sin este
         bloque, un dato rechazado por la validación —el barrio en
         blanco, por ejemplo— cerraba el modal sin guardar y sin decir
         nada, y parecía que el sistema había ignorado el cambio. --}}
    @if($errors->any())
        <div class="alert alert-danger">
            <h6 class="mb-2"><i class="fas fa-exclamation-triangle mr-1"></i> No se guardó: revise estos datos</h6>
            <ul class="mb-0 pl-3">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    @if(session('success'))
        <div class="alert alert-success">
            {{ session('success') }}
        </div>
    @endif

    {{-- Aviso de clasificacion fiscal: el IVA del servicio no cuadra
         con el estrato del contrato. AVISA, no bloquea — puede haber
         razones legitimas, como un contrato empresarial en una
         direccion de estrato bajo. --}}
    @if(session('avisos_fiscales') && count(session('avisos_fiscales')))
        <div class="alert alert-warning">
            <h5 class="mb-2"><i class="fas fa-exclamation-triangle mr-1"></i> Revise el IVA de este contrato</h5>
            <ul class="mb-1">
                @foreach(session('avisos_fiscales') as $aviso)
                    <li>{{ $aviso }}</li>
                @endforeach
            </ul>
            <small class="text-muted">
                El internet residencial de estratos 1, 2 y 3 está excluido de IVA; para los demás se
                grava a la tarifa general. Si la clasificación está mal, corríjala en el servicio.
            </small>
        </div>
    @endif


    @if(session('error'))
        <div class="alert alert-danger">
            {{ session('error') }}
        </div>
    @endif

    {{-- Lo que quedó pendiente tras ceder: saldo a favor del cedente,
         descripción de la ONT en la OLT… Quien cedió tiene que verlo,
         no enterarse cuando reclamen. --}}
    @if(session('cesion_avisos'))
        <div class="alert alert-warning">
            <strong><i class="fas fa-exclamation-triangle mr-1"></i> Queda por hacer tras la cesión:</strong>
            <ul class="mb-0 mt-1 pl-3">
                @foreach(session('cesion_avisos') as $aviso)
                    <li>{{ ucfirst($aviso) }}.</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- ============================================================
         CESIÓN: de dónde salió o a quién pasó este contrato.

         Sin esto, un contrato «Cedido» parece uno más de los cerrados,
         y el nuevo parece un alta sin historia.
         ============================================================ --}}
    @php
        $cambiosDeTitular = $contract->cambiosDeTitular()->with(['fromClient', 'toClient'])->get();
        $cesionSaliente = $contract->cesionSaliente()->with(['toContract', 'toClient'])->first();
        $cesionEntrante = $contract->cesionEntrante()->with(['fromContract', 'fromClient'])->first();
    @endphp

    @if($cambiosDeTitular->isNotEmpty())
        <div class="alert alert-info d-flex align-items-start flex-wrap">
            <i class="fas fa-exchange-alt fa-lg mr-3 mt-1"></i>
            <div>
                <strong>Contrato cedido</strong>
                @foreach($cambiosDeTitular as $cambio)
                    <div class="small">
                        {{ $cambio->ceded_at->format('d/m/Y') }}:
                        de {{ $cambio->fromClient?->fullName() ?? '—' }}
                        a {{ $cambio->toClient?->fullName() ?? '—' }}.
                        <span class="text-muted">Motivo: {{ $cambio->reason }}</span>
                    </div>
                @endforeach
                <small class="d-block text-muted">
                    Las facturas emitidas antes de cada cesión siguen a nombre de quien era el titular.
                </small>
            </div>
        </div>
    @endif

    @if($cesionSaliente)
        <div class="alert alert-secondary d-flex align-items-center flex-wrap">
            <i class="fas fa-exchange-alt fa-lg mr-3"></i>
            <div>
                <strong>Contrato cedido</strong> el {{ $cesionSaliente->ceded_at->format('d/m/Y') }}
                a {{ trim($cesionSaliente->toClient?->name . ' ' . $cesionSaliente->toClient?->last_name) }},
                que sigue con el servicio en el contrato
                <a href="{{ route('contracts.show', $cesionSaliente->to_contract_id) }}">
                    {{ $cesionSaliente->toContract?->numero_visible }}</a>.
                <small class="d-block text-muted">
                    Las facturas y pagos de este contrato siguen a nombre del titular anterior.
                    Motivo: {{ $cesionSaliente->reason }}
                </small>
            </div>
        </div>
    @endif

    @if($cesionEntrante)
        <div class="alert alert-info d-flex align-items-center flex-wrap">
            <i class="fas fa-exchange-alt fa-lg mr-3"></i>
            <div>
                <strong>Recibido por cesión</strong> el {{ $cesionEntrante->ceded_at->format('d/m/Y') }}
                del contrato
                <a href="{{ route('contracts.show', $cesionEntrante->from_contract_id) }}">
                    {{ $cesionEntrante->fromContract?->numero_visible }}</a>,
                de {{ trim($cesionEntrante->fromClient?->name . ' ' . $cesionEntrante->fromClient?->last_name) }}.
                @if($contract->billing_start_date && $contract->billing_start_date->isFuture())
                    <small class="d-block text-muted">
                        Se le empieza a facturar desde el {{ $contract->billing_start_date->format('d/m/Y') }}:
                        el mes de la cesión lo pagó el titular anterior.
                    </small>
                @endif
            </div>
        </div>
    @endif

    @if(session('success'))
        <div class="modal fade" id="successModal" tabindex="-1" aria-labelledby="successModalLabel" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title" id="successModalLabel">Éxito</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        {{ session('success') }}
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-success" data-bs-dismiss="modal">Cerrar</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
        <div class="row d-flex justify-content-center">

            <div class="card col-md-10">
                <div class="card-head d-flex justify-content-between align-items-center p-3 flex-wrap">
                    <p class="mb-0"><strong>Número de contrato:</strong> <strong class="text-info">{{$contract->contract_number}}</strong></p>

                    @php
                        // El catálogo es la fuente de verdad. Un estado que
                        // no esté en él —escrito a mano en una importación—
                        // se pinta tal cual, sin explicación.
                        $estadoActual = \App\Models\ContractStatusOption::porNombre($contract->status);
                        $esBaja = \App\Billing\Enums\ContractStatus::esFinal($contract->status);
                    @endphp

                    <p class="mb-0">
                        <strong>Estado:</strong>
                        <strong class="badge badge-{{ \App\Models\ContractStatusOption::colorDe($contract->status) }}"
                                @if($estadoActual?->description) title="{{ $estadoActual->description }}" @endif>
                            {{ $contract->status }}
                        </strong>

                        {{-- Que se vea de una vez que a este contrato ya no
                             se le factura: es la consecuencia que importa y
                             la que genera preguntas si no se dice. --}}
                        @if($esBaja)
                            <span class="badge badge-secondary ml-1">Ya no se factura</span>
                        @endif
                    </p>

                    <div>
                        @can('contracts.status')
                            <button type="button" class="btn btn-outline-secondary btn-sm"
                                    data-toggle="modal" data-target="#ordenAdministrativa">
                                <i class="fas fa-exchange-alt mr-1"></i> Cambiar estado
                            </button>
                        @endcan

                        {{-- El documento que firma el cliente. Se genera
                             cuando se pide, no se guarda: si se corrige un
                             dato, lo impreso sale con el dato de hoy. --}}
                        <button type="button" class="btn btn-outline-dark btn-sm" data-bs-toggle="modal"
                                data-bs-target="#contratoPdfModal">
                            <i class="far fa-file-pdf mr-1"></i> Mostrar PDF del contrato
                        </button>

                        {{-- Cambio de titular sin cortar el servicio. Un
                             contrato terminado ya no tiene nada que ceder. --}}
                        @can('contracts.cede')
                            @unless($esBaja)
                                <a href="{{ route('contracts.cession.create', $contract) }}"
                                   class="btn btn-outline-primary btn-sm">
                                    <i class="fas fa-user-friends mr-1"></i> Ceder contrato
                                </a>
                            @endunless
                        @endcan
                    </div>
                </div>
            </div>

            {{-- ============================================================
                 EL CONTRATO EN PDF

                 El formato único de la CRC, con los datos del cliente y del
                 plan. Se abre solo al crear el contrato —lo primero que hay
                 que hacer con un alta es imprimirlo y firmarlo— y desde el
                 botón cuando haga falta otra copia.
                 ============================================================ --}}
            <div class="modal fade" id="contratoPdfModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-xl">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title">
                                <i class="far fa-file-pdf mr-1"></i>
                                Contrato de servicios {{ $contract->numero_visible }}
                            </h5>
                            <button type="button" class="btn-danger" data-bs-dismiss="modal" aria-label="Cerrar">
                                <i class="far fa-window-close"></i>
                            </button>
                        </div>
                        <div class="modal-body p-0">
                            {{-- El PDF se carga al abrir el modal y no con la
                                 página: son tres páginas que nadie mira si no
                                 pulsa el botón. --}}
                            <iframe id="contratoPdfVisor" src="" style="width: 100%; height: 70vh; border: 0;"></iframe>
                        </div>
                        <div class="modal-footer justify-content-between">
                            <small class="text-muted">
                                Imprímalo, fírmelo con el cliente y consérvelo.
                            </small>
                            <div>
                                <button type="button" class="btn btn-primary" id="contratoPdfImprimir">
                                    <i class="fas fa-print mr-1"></i> Imprimir
                                </button>
                                <a href="{{ route('contracts.pdf', [$contract, 'descargar' => 1]) }}"
                                   class="btn btn-success">
                                    <i class="fas fa-download mr-1"></i> Guardar
                                </a>
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cerrar</button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            @can('contracts.status')
                {{-- ============================================================
                     ORDEN ADMINISTRATIVA.

                     No es trabajo de campo: es un cambio de papeles. Se crea
                     y se cierra en el mismo paso, y deja constancia de quién
                     lo pidió, de qué estado a cuál y por qué.

                     El motivo es obligatorio porque es lo único que explicará
                     el cambio dentro de seis meses.
                     ============================================================ --}}
                <div class="modal fade" id="ordenAdministrativa" tabindex="-1" role="dialog" aria-hidden="true">
                    <div class="modal-dialog" role="document">
                        <form method="POST" action="{{ route('technicals_orders.administrative') }}">
                            @csrf
                            <input type="hidden" name="contract_id" value="{{ $contract->id }}">

                            <div class="modal-content">
                                <div class="modal-header bg-secondary text-white">
                                    <h5 class="modal-title">
                                        <i class="fas fa-exchange-alt mr-1"></i> Cambiar el estado del contrato
                                    </h5>
                                    <button type="button" class="close text-white" data-dismiss="modal">
                                        <span aria-hidden="true">&times;</span>
                                    </button>
                                </div>

                                <div class="modal-body">
                                    <p class="text-muted small">
                                        Queda registrada una <strong>orden administrativa</strong> cerrada, con su
                                        motivo, en el historial del contrato y en la trazabilidad del sistema.
                                    </p>

                                    <div class="form-group">
                                        <label>Estado actual</label>
                                        <input type="text" class="form-control" value="{{ $contract->status }}" disabled>
                                    </div>

                                    <div class="form-group">
                                        <label for="target_contract_status">
                                            Nuevo estado <span class="text-danger">*</span>
                                        </label>
                                        <select name="target_contract_status" id="target_contract_status"
                                                class="form-control" required>
                                            <option value="">Seleccione…</option>
                                            {{-- Del catálogo: lo que se cree en «Gestión del
                                                 sistema» se puede asignar aquí el mismo día. --}}
                                            @foreach(\App\Models\ContractStatusOption::activos() as $estado)
                                                @continue($estado->name === $contract->status)
                                                <option value="{{ $estado->name }}">
                                                    {{ $estado->name }}@if($estado->description) — {{ $estado->description }}@endif
                                                </option>
                                            @endforeach
                                        </select>
                                    </div>

                                    <div class="form-group mb-0">
                                        <label for="initial_comment">
                                            Motivo <span class="text-danger">*</span>
                                        </label>
                                        <textarea name="initial_comment" id="initial_comment" rows="3"
                                                  class="form-control" required
                                                  placeholder="Por qué se cambia. Ej.: el cliente solicitó el retiro el 12/09."></textarea>
                                    </div>
                                </div>

                                <div class="modal-footer">
                                    <button type="button" class="btn btn-outline-secondary" data-dismiss="modal">Cancelar</button>
                                    <button type="submit" class="btn btn-primary">Cambiar estado</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            @endcan
            <div class="card col-md-5 ml-md-1 mr-md-1">
                <div class="card-header row">
                    <div class="col-md-9 col-8">
                        <h3><i class="far fa-user"></i> Datos personales</h3>
                    </div>

                    {{-- Sin cliente visible no hay nada que editar, y el
                         formulario ni siquiera se puede armar: route() necesita
                         su id. Pasa cuando el cliente quedó sin `company_id` —
                         el alcance de empresa lo esconde aunque la fila exista.
                         Se repara con `php artisan gestisp:empresas-migrar
                         --aplicar`. --}}
                    @if($contract?->client)
                    <div class="col-4 col-md-3 text-right">
                        <button type="button" class="btn btn-info" data-bs-toggle="modal" data-bs-target="#editPersonalData">
                            <i class="fas fa-edit"></i>
                        </button>
                    </div>
                    <!-- Modal -->
                    <div class="modal fade" id="editPersonalData" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title" id="exampleModalLabel">Modificar datos personales</h5>
                                    <button type="button" class="btn-danger" data-bs-dismiss="modal" aria-label="Close"><i class="far fa-window-close"></i></button>
                                </div>
                                <div class="modal-body">
                                    <form action="{{ route('clients.update', $contract?->client?->id) }}" method="post">
                                        @csrf
                                        @method('put')
                                        <div class="form-group">
                                            <label for="">Número de teléfono principal:</label>
                                            <input type="text" name="number_phone" class="form-control" value="{{ $contract?->client?->number_phone }}">
                                        </div>
                                        <div class="form-group">
                                            <label for="">Número de teléfono adicional:</label>
                                            <input type="text" name="aditional_phone" class="form-control" value="{{ $contract?->client?->aditional_phone }}">
                                        </div>
                                        <div class="form-group">
                                            <label for="">Correo electrónico:</label>
                                            <input type="text" name="email" class="form-control" value="{{ $contract?->client?->email }}">
                                        </div>
                                        <div class="text-center">
                                            <hr>
                                            <input type="submit" class="btn btn-success" value="Guardar">
                                            <button type="button" class="btn btn-danger" data-bs-dismiss="modal">Cancelar</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                    @endif

                </div>
                <div class="card-body row">
                    @unless($contract?->client)
                        <p class="col-12 text-danger">
                            <i class="fas fa-exclamation-triangle mr-1"></i>
                            El cliente de este contrato no está visible: quedó sin empresa asignada.
                            Ejecute <code>php artisan gestisp:empresas-migrar --aplicar</code>.
                        </p>
                    @endunless
                    <p class="col-6"><strong>Número de Documento:</strong> {{ $contract?->client?->identity_number }}</p>
                    <p class="col-6"><strong>Nombre completo:</strong> {{ $contract?->client?->name }} {{ $contract?->client?->last_name }}</p>
                    <p class="col-6"><strong>Tipo de cliente:</strong> {{ $contract?->client?->type_client }}</p>
                    <p class="col-6"><strong>Teléfono:</strong> {{ $contract?->client?->number_phone }}</p>
                    <p class="col-6"><strong>Teléfono adicional:</strong> {{ $contract?->client?->aditional_phone }}</p>
                    <p class="col-6"><strong>Email:</strong> {{ $contract?->client?->email }}</p>
                    <p class="col-6"><strong>Fecha de nacimiento:</strong> {{ $contract?->client?->birthday }}</p>
                    <p class="col-6"><strong>Creado por:</strong> {{ $contract?->client?->user?->name }}</p>
                </div>
            </div>

            <div class="card col-md-5 ml-md-1 mr-md-1">
                <div class="card-header row">

                    <div class="col-8 col-md-9">
                        <h3><i class="fas fa-map-marked-alt"></i> Datos de residencia</h3>
                    </div>
                    <div class="col-4 col-md-3 text-right">
                        <button type="button" class="btn btn-info" data-bs-toggle="modal" data-bs-target="#editAddressData">
                            <i class="fas fa-edit"></i>
                        </button>
                    </div>

                    <!-- Modal -->
                    <div class="modal fade" id="editAddressData" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
                        <div class="modal-dialog modal-lg">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title" id="exampleModalLabel">Modificar datos de residencia</h5>
                                    <button type="button" class="btn-danger" data-bs-dismiss="modal" aria-label="Close"><i class="far fa-window-close"></i></button>
                                </div>
                                <div class="modal-body">
                                    <form action="{{ route('contracts.update', $contract->id) }}" method="post">
                                        @csrf
                                        @method('put')
                                        <div class="row">
                                            @include('gestisp.partials.departamento-municipio', [
                                                'departamento' => $contract->department,
                                                'municipio' => $contract->municipality,
                                                'modal' => '#editAddressData',
                                            ])
                                        </div>
                                        <div class="form-group">
                                            <label for="neighborhood">Barrio / Vereda: <span class="text-danger">*</span></label>
                                            <input type="text" name="neighborhood" id="neighborhood" class="form-control" value="{{ $contract->neighborhood }}" required>
                                        </div>
                                        @php
                                            // Sin mapa en este modal: la sugerencia sale de la
                                            // ubicación ya guardada, si la hay.
                                            $parametrosDireccion = [
                                                'valor' => $contract->address,
                                                'coordenadas' => $contract->isGeolocated() ? [$contract->latitude, $contract->longitude] : null,
                                                // Obligatoria, pero el parcial solo exige las
                                                // partes si NO hay dirección guardada: dejarlas
                                                // en blanco conserva la que ya tenía.
                                                'requerido' => true,
                                            ];
                                        @endphp
                                        <div class="form-group">
                                            @include('gestisp.partials.direccion', $parametrosDireccion)
                                        </div>
                                        <div class="form-group">
                                            <label for="">Tipo de vivienda: <span class="text-danger">*</span></label>
                                            <select name="home_type" id="" class="form-control" required>
                                                <option value="{{ $contract->home_type }}">{{ $contract->home_type }}</option>
                                                <option value="Propia">Propia</option>
                                                <option value="En Arriendo">En Arriendo</option>
                                                <option value="Otra">Otra</option>
                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label for="">Estrato social:</label>
                                            <select name="social_stratum" id="" class="form-control">
                                                <option value="{{ $contract->social_stratum }}">{{ $contract->social_stratum }}</option>
                                                <option value="1">1</option>
                                                <option value="2">2</option>
                                                <option value="3">3</option>
                                                <option value="4">4</option>
                                                <option value="5">5</option>
                                                <option value="6">6</option>
                                            </select>
                                        </div>
                                        <div class="text-center">
                                            <hr>
                                            <input type="submit" class="btn btn-success" value="Guardar">
                                            <button type="button" class="btn btn-danger" data-bs-dismiss="modal">Cancelar</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- ============================================================
                         Ubicación de la vivienda

                         Va junto a la dirección y no en una pantalla aparte
                         porque son el mismo dato dicho de dos maneras: la
                         dirección es como se llega preguntando, el punto es
                         dónde queda de verdad. En zona rural y en barrios sin
                         nomenclatura, el punto es lo único que sirve.
                         ============================================================ --}}
                    <div class="modal fade" id="editLocationData" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-lg">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">
                                        {{ $contract->isGeolocated() ? 'Ajustar la ubicación de la vivienda' : 'Ubicar la vivienda en el mapa' }}
                                    </h5>
                                    <button type="button" class="btn-danger" data-bs-dismiss="modal" aria-label="Cerrar">
                                        <i class="far fa-window-close"></i>
                                    </button>
                                </div>
                                <div class="modal-body">
                                    <form action="{{ route('contracts.location.update', $contract->id) }}" method="post">
                                        @csrf
                                        @method('put')

                                        @php
                                            // Los parámetros se arman aquí y no dentro de la
                                            // directiva include: Blade corta su argumento en el
                                            // primer paréntesis que cree de cierre sin contar los
                                            // corchetes, y una expresión con arrays anidados en
                                            // varias líneas compila partida.
                                            $parametrosSelector = [
                                                'mapId' => 'mapaSelectorContrato',
                                                'latitude' => $contract->latitude,
                                                'longitude' => $contract->longitude,
                                                'height' => '380px',
                                                'allowClear' => $contract->isGeolocated(),
                                                // La dirección registrada, lista para buscarla en el mapa.
                                                'busqueda' => \App\Support\Direccion::paraBuscar($contract->address, $contract->municipality, $contract->department),
                                                'help' => 'Marque la puerta de la vivienda. Si está en sitio, "Estoy aquí" toma la posición del dispositivo, que es la más fiable.',
                                            ];
                                        @endphp

                                        @include('gestisp.partials.location-picker', $parametrosSelector)

                                        <div class="text-center mt-3">
                                            <hr>
                                            <input type="submit" class="btn btn-success" value="Guardar ubicación">
                                            <button type="button" class="btn btn-danger" data-bs-dismiss="modal">Cancelar</button>
                                        </div>
                                        @if($contract->isGeolocated())
                                            <small class="form-text text-muted text-center">
                                                Para dejar el contrato sin ubicación, pulse «Quitar» y guarde.
                                            </small>
                                        @endif
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
                <div class="card-body row">
                    <p class="col-6"><strong>Departamento:</strong> {{ $contract->department ?? 'N/A' }}</p>
                    <p class="col-6"><strong>Municipio:</strong> {{ $contract->municipality ?? 'N/A' }}</p>
                    <p class="col-6"><strong>Barrio:</strong> {{ $contract->neighborhood }}</p>
                    <p class="col-6"><strong>Dirección:</strong> {{ $contract->address }}</p>
                    <p class="col-6"><strong>Tipo de vivienda:</strong> {{ $contract->home_type }}</p>
                    <p class="col-6"><strong>Estrato social:</strong> {{ $contract->social_stratum }}</p>

                    <div class="col-12">
                        <hr class="mt-0 mb-2">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <strong><i class="fas fa-map-pin text-danger mr-1"></i> Ubicación de la vivienda</strong>
                            <button type="button" class="btn btn-sm btn-outline-info"
                                    data-bs-toggle="modal" data-bs-target="#editLocationData">
                                <i class="fas fa-map-marked-alt"></i>
                                {{ $contract->isGeolocated() ? 'Ajustar' : 'Agregar ubicación' }}
                            </button>
                        </div>

                        @if($contract->isGeolocated())
                            @php
                                $parametrosMapa = [
                                    'mapId' => 'mapaContrato',
                                    'height' => '240px',
                                    'markers' => [[
                                        'lat' => $contract->latitude,
                                        'lng' => $contract->longitude,
                                        'title' => 'Vivienda del cliente',
                                        'icon' => 'fa-home',
                                        'color' => 'primary',
                                    ]],
                                ];
                            @endphp

                            @include('gestisp.partials.location-map', $parametrosMapa)

                            <small class="text-muted d-block mt-2">
                                <i class="fas fa-info-circle"></i>
                                {{ $contract->location_source_label ?? 'Origen no registrado' }}
                                @if($contract->located_at)
                                    · {{ $contract->located_at->format('Y-m-d H:i') }}
                                @endif
                                @if($contract->locatedBy)
                                    · {{ trim($contract->locatedBy?->name . ' ' . $contract->locatedBy?->last_name) }}
                                @endif
                                <br>
                                <span class="text-monospace">{{ $contract->latitude }}, {{ $contract->longitude }}</span>
                            </small>

                            {{-- Cajas cercanas: se piden al pulsar y no al abrir la
                                 ficha porque la ocupación se calcula en el momento
                                 y el puerto libre de hace un rato puede estar
                                 ocupado ahora. --}}
                            <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="btnCajasCercanas">
                                <i class="fas fa-box"></i> Ver cajas NAP cercanas
                            </button>
                            <div id="cajasCercanas" class="mt-2"></div>
                        @else
                            <div class="alert alert-warning py-2 mb-0 small">
                                <i class="fas fa-exclamation-triangle"></i>
                                Este servicio todavía no está ubicado en el mapa. Sin el punto no se
                                puede sugerir la caja NAP más cercana ni comprobar que las órdenes se
                                cierren en el sitio del cliente.
                            </div>
                        @endif
                    </div>
                </div>
            </div>
            <div class="card col-md-5 ml-md-1 mr-md-1">
                <div class="card-header row">
                    <div class="col-8 col-md-9">
                        <h3><i class="fas fa-network-wired"></i> Datos del servicio</h3>
                    </div>

                    <div class="col-4 col-md-3 text-right">
                        <button type="button" class="btn btn-info" data-bs-toggle="modal" data-bs-target="#editServiceData">
                            <i class="fas fa-edit"></i>
                        </button>
                    </div>

                    <!-- Modal -->
                    <div class="modal fade" id="editServiceData" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title" id="exampleModalLabel">Modificar datos del servicio</h5>
                                    <button type="button" class="btn-danger" data-bs-dismiss="modal" aria-label="Close"><i class="far fa-window-close"></i></button>
                                </div>
                                <div class="modal-body">
                                    <form action="{{ route('contracts.update', $contract->id) }}" method="post">
                                        @csrf
                                        @method('put')
                                        <div class="form-group">
                                            <label for="">Plan:</label>
                                            <select name="plan_id" id="" class="form-control">
                                                @foreach($plans as $plan)
                                                    <option  value="{{ $plan->id }}" {{ $contract->plan_id == $plan->id ? 'selected' : ''}}>
                                                        {{ $plan->name }}
                                                    </option>
                                                @endforeach

                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label for="">Grupo de afinidad:</label>
                                            <select name="affinity_group_id" id="grupoDelAfinidad" class="form-control">
                                                <option value="">Sin grupo</option>
                                                @foreach($gruposAfinidad as $grupoAfinidad)
                                                    <option value="{{ $grupoAfinidad->id }}"
                                                            data-electronica="{{ $grupoAfinidad->requires_electronic_invoicing ? '1' : '0' }}"
                                                            @selected($contract->affinity_group_id == $grupoAfinidad->id)>
                                                        {{ $grupoAfinidad->etiqueta() }}@unless($grupoAfinidad->active) (inactivo)@endunless
                                                    </option>
                                                @endforeach
                                            </select>
                                            <small class="form-text text-muted">
                                                Cambiarlo afecta a los documentos futuros de este
                                                contrato. Los ya emitidos no se tocan.
                                            </small>
                                        </div>

                                        <div class="form-group">
                                            <label for="">Cláusula de permanencia:</label>
                                            <input type="number" name="permanence_clause" class="form-control" value="{{ $contract->permanence_clause }}">
                                        </div>

                                        <div class="text-center">
                                            <hr>
                                            <input type="submit" class="btn btn-success" value="Guardar">
                                            <button type="button" class="btn btn-danger" data-bs-dismiss="modal">Cancelar</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card-body row">
                    <p class="col-6"><strong>Plan de servicio:</strong> {{ $contract->plan?->name ?? '—' }}</p>
                    <p class="col-6"><strong>Clausula de permanencia:</strong> {{ $contract->permanence_clause }} Meses</p>

                    {{-- El grupo y, sobre todo, SU CONSECUENCIA. Se pone el
                         nombre del grupo porque hace falta para cambiarlo,
                         pero lo que se lee de un vistazo es que tipo de
                         documento emite. --}}
                    {{-- Solo el grupo. Que documento emite es una propiedad
                         DEL GRUPO y se consulta en su propio modulo, no aqui:
                         esta pantalla la abre a diario quien atiende al
                         cliente, y no necesita esa clasificacion para nada
                         de lo que hace. --}}
                    <p class="col-12 mb-0">
                        <strong>Grupo de afinidad:</strong>
                        @if($contract->affinityGroup)
                            {{ $contract?->affinityGroup?->etiqueta() }}
                        @else
                            <span class="badge badge-warning">
                                <i class="fas fa-exclamation-triangle mr-1"></i>Sin grupo asignado
                            </span>
                        @endif
                    </p>
                </div>
            </div>
            <div class="card col-md-5 ml-md-1 mr-md-1">
                <div class="card-header row">
                    <div class="col-8 col-md-9">
                        <h3><i class="fas fa-cogs"></i> Datos técnicos</h3>
                    </div>

                    <div class="col-4 col-md-3 text-right">
                        <button type="button" class="btn btn-info" data-bs-toggle="modal" data-bs-target="#editTechnicalData">
                            <i class="fas fa-edit"></i>
                        </button>
                    </div>

                    <!-- Modal -->
                    <div class="modal fade" id="editTechnicalData" tabindex="-1" aria-labelledby="exampleModalLabel" aria-hidden="true">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title" id="exampleModalLabel">Modificar datos técnicos</h5>
                                    <button type="button" class="btn-danger" data-bs-dismiss="modal" aria-label="Close"><i class="far fa-window-close"></i></button>
                                </div>
                                <div class="modal-body">
                                    <form action="{{ route('contracts.update', $contract->id) }}" method="post">
                                        @csrf
                                        @method('put')
                                        {{-- ============================================================
                                             NAP y puerto

                                             Antes era texto libre y servía para anotar, no
                                             para saber si un puerto estaba ocupado. Ahora se
                                             elige la caja y, dentro de ella, un puerto que
                                             de verdad esté DISPONIBLE: los ocupados por otro
                                             cliente ni siquiera aparecen.
                                             ============================================================ --}}
                                        <div class="form-group">
                                            <label>Caja NAP:</label>
                                            <select class="form-control" id="napBoxSelect">
                                                <option value="">Sin caja asignada</option>
                                                @foreach($napBoxes as $caja)
                                                    <option value="{{ $caja->id }}"
                                                        @selected($contract->napPort?->nap_box_id === $caja->id)>
                                                        {{ $caja->etiqueta }}
                                                        @if($caja->etiqueta_secundaria) — {{ $caja->etiqueta_secundaria }} @endif
                                                        ({{ $caja->puertosDisponibles() }} libres)
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="form-group">
                                            <label>Puerto de la caja:</label>
                                            <select class="form-control" name="nap_port_id" id="napPortSelect">
                                                <option value="">Sin puerto</option>
                                            </select>
                                            <small class="form-text text-muted">
                                                Solo se listan los puertos libres, más el que ya tiene este contrato.
                                            </small>
                                        </div>
                                        @if($contract->nap_port && !$contract->nap_port_id)
                                            <div class="alert alert-light border py-2">
                                                <small>
                                                    Anotación anterior: <strong>{{ $contract->nap_port }}</strong>.
                                                    Se conserva como histórico; elija la caja y el puerto reales arriba.
                                                </small>
                                            </div>
                                        @endif
                                        <div class="form-group">
                                            <label for="">Serial del CPE:</label>
                                            <input type="text" class="form-control" name="cpe_sn" value="{{ $contract->cpe_sn }}">
                                        </div>
                                        <div class="form-group">
                                            <label for="">Usuario pppoe:</label>
                                            <input type="text" class="form-control" name="user_pppoe" value="{{ $contract->user_pppoe }}">
                                        </div>
                                        <div class="form-group">
                                            <label for="">Contraseña pppoe:</label>
                                            <input type="text" class="form-control" name="password_pppoe" value="{{ $contract->password_pppoe }}">
                                        </div>
                                        <div class="form-group">
                                            <label for="">SSID del Wifi:</label>
                                            <input type="text" class="form-control" name="ssid_wifi" value="{{ $contract->ssid_wifi }}">
                                        </div>
                                        <div class="form-group">
                                            <label for="">Contraseña del Wifi:</label>
                                            <input type="text" class="form-control" name="password_wifi" value="{{ $contract->password_wifi }}">
                                        </div>

                                        <div class="text-center">
                                            <hr>
                                            <input type="submit" class="btn btn-success" value="Guardar">
                                            <button type="button" class="btn btn-danger" data-bs-dismiss="modal">Cancelar</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                {{-- ============================================================
                     Diagnóstico de la conexión

                     Es para quien contesta el teléfono: cuando el cliente
                     llama diciendo "no tengo internet", aquí se ve en
                     segundos si la cuenta está conectada, con qué IP, y
                     cómo está la ONT — sin entrar a otros tres módulos.

                     Se carga por AJAX porque consulta el Mikrotik, que es
                     una llamada de red que puede tardar o fallar: la ficha
                     tiene que abrir al instante igual.
                     ============================================================ --}}
                <div class="card-body pb-0" id="diagnosticoConexion"
                     data-url="{{ route('contracts.diagnostics', $contract) }}">
                    <div class="text-muted">
                        <span class="spinner-border spinner-border-sm"></span>
                        Consultando el estado de la conexión...
                    </div>
                </div>

                <div class="card-body row">
                    {{-- Si el contrato está en una caja documentada se
                         enlaza: desde la ficha se llega a ver qué otros
                         clientes cuelgan de la misma caja, que es lo
                         primero que se mira cuando "se cayó el barrio".
                         Si solo hay la anotación vieja de texto, se
                         muestra tal cual para no perder el dato. --}}
                    <p class="col-6"><strong>NAP y puerto:</strong>
                        @if($contract->napPort)
                            <a href="{{ route('naps.show', $contract->napPort->nap_box_id) }}">
                                {{ $contract->napPort->napBox->etiqueta }} / P{{ $contract->napPort->number }}
                            </a>
                        @else
                            {{ $contract->nap_port ?: '—' }}
                        @endif
                    </p>
                    <p class="col-6"><strong>Serial del CPE:</strong> {{ $contract->cpe_sn }}</p>
                    <p class="col-6"><strong>Usuario PPPoE:</strong> {{ $contract->user_pppoe }}</p>
                    <p class="col-6"><strong>Contraseña PPPoE:</strong> {{ $contract->password_pppoe }}</p>
                    <p class="col-6"><strong>SSID del Wifi:</strong> {{ $contract->ssid_wifi }}</p>
                    <p class="col-6"><strong>Contraseña del Wifi:</strong> {{ $contract->password_wifi }}</p>
                    <p class="col-6"><strong>Contrato realizado por:</strong> {{ $contract->user?->name }} {{ $contract->user?->last_name }} </p>
                    <p class="col-6"><strong>Fecha de creación:</strong> {{ $contract->created_at }} </p>
                    <p class="col-6"><strong>Fecha de activación:</strong> {{ $contract->activation_date ?? 'N/A'}} </p>
                    <p class="col-6"><strong>Última actualización:</strong> {{ $contract->updated_at }} </p>

                </div>
            </div>

            <div class="card col-md-10">
                <div class="card-header">
                    <h3><i class="fas fa-location-arrow"></i> Acciones con el contrato</h3>
                </div>
                <div class="card-body text-center">
                    <a href="{{ route('technicals_orders.create', $contract) }}" class="btn btn-info mb-1 mt-1 col-8 col-md-3" title="Crear incidencia a contrato">Crear orden técnica</a>
                    <!-- Button trigger modal -->
                    <button type="button" class="btn btn-success mb-1 mt-1 col-8 col-md-3" data-bs-toggle="modal" data-bs-target="#staticBackdrop">
                        Agregar Cargo Adicional
                    </button>

                    {{-- Descuento del contrato: lo que hace falta para una
                         promocion sin tener que emitir la factura completa y
                         corregirla despues con una nota credito. --}}
                    @can('contracts.edit')
                        <button type="button" class="btn btn-warning mb-1 mt-1 col-8 col-md-3"
                                data-bs-toggle="modal" data-bs-target="#modalDescuento">
                            @if($contract->descuentoVigente())
                                Descuento:
                                {{ $contract->discount_type === \App\Billing\Enums\DiscountType::Porcentaje
                                    ? rtrim(rtrim(number_format((float) $contract->discount_value, 2, ',', '.'), '0'), ',') . '%'
                                    : '$' . number_format((float) $contract->discount_value, 0, ',', '.') }}
                                @if($contract->descuentosRestantes() !== null)
                                    ({{ $contract->descuentosRestantes() }} factura(s) más)
                                @endif
                            @else
                                Aplicar descuento
                            @endif
                        </button>

                        <div class="modal fade" id="modalDescuento" tabindex="-1" aria-hidden="true">
                            <div class="modal-dialog">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title">Descuento del contrato</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body text-left">
                                        <form method="POST" action="{{ route('contracts.discount', $contract) }}">
                                            @csrf

                                            <div class="form-group mb-3">
                                                <label for="discount_type">Tipo</label>
                                                <select name="discount_type" id="discount_type" class="form-control">
                                                    <option value="">Sin descuento</option>
                                                    @foreach(\App\Billing\Enums\DiscountType::cases() as $tipo)
                                                        <option value="{{ $tipo->value }}"
                                                            {{ old('discount_type', $contract->discount_type?->value) === $tipo->value ? 'selected' : '' }}>
                                                            {{ $tipo->label() }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>

                                            <div class="form-group mb-3">
                                                <label for="discount_value">Valor</label>
                                                <input type="number" step="0.01" min="0" class="form-control"
                                                       id="discount_value" name="discount_value"
                                                       value="{{ old('discount_value', $contract->discount_value) }}">
                                                <small class="form-text text-muted">
                                                    En porcentaje, sobre el precio de los servicios del plan.
                                                    En valor fijo, se reparte entre ellos.
                                                </small>
                                            </div>

                                            <div class="form-group mb-3">
                                                <label for="discount_months">Meses</label>
                                                <input type="number" min="1" max="60" class="form-control"
                                                       id="discount_months" name="discount_months"
                                                       value="{{ old('discount_months', $contract->discount_months) }}">
                                                <small class="form-text text-muted">
                                                    En blanco, no caduca. Con un número, se agota solo:
                                                    lleva {{ (int) $contract->discount_applied }} factura(s) aplicado.
                                                </small>
                                            </div>

                                            <div class="form-group mb-3">
                                                <label for="discount_reason">Motivo</label>
                                                <input type="text" maxlength="255" class="form-control"
                                                       id="discount_reason" name="discount_reason"
                                                       value="{{ old('discount_reason', $contract->discount_reason) }}"
                                                       placeholder="Promoción de instalación, retención de cliente...">
                                            </div>

                                            <div class="alert alert-warning py-2 small mb-3">
                                                El descuento se aplica a los servicios del plan, no a los cargos
                                                adicionales, y el IVA se calcula sobre el valor ya descontado.
                                            </div>

                                            <div class="form-group">
                                                <button type="submit" class="btn btn-success">Guardar</button>
                                                <button type="button" class="btn btn-danger" data-bs-dismiss="modal">Cerrar</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endcan

                    <!-- Modal -->
                    <div class="modal fade" id="staticBackdrop" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="staticBackdropLabel" aria-hidden="true">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title" id="">Agregar cargo adicional a contrato</h5>
                                    <button type="button" class="btn-danger" data-bs-dismiss="modal" aria-label="Close"><i class="far fa-window-close"></i></button>
                                </div>
                                <div class="modal-body">
                                    <form method="POST" action="{{ route('additionalCharges.store') }}">
                                        @csrf

                                        <input type="text" value="{{$contract->id}}" name="contract_id" hidden="hidden">

                                        <!-- Description -->
                                        <div class="form-group mb-3 text-left">
                                            <label for="description">Descripción:</label>
                                            <input type="text" class="form-control @error('description') is-invalid @enderror" id="description" name="description" value="{{ old('description') }}" required>
                                            @error('description')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>

                                        <!-- Amount -->
                                        <div class="form-group mb-3 text-left">
                                            <label for="amount">Monto:</label>
                                            <input type="number" step="0.01" class="form-control @error('amount') is-invalid @enderror" id="amount" name="amount" value="{{ old('amount') }}" required>
                                            @error('amount')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>

                                        {{-- IVA del cargo. El monto de arriba es la BASE;
                                             el IVA se calcula encima, como en los servicios.
                                             Una reconexión o un equipo van al 19%. --}}
                                        <div class="form-group mb-3 text-left">
                                            <label for="tax_percentage">IVA (%):</label>
                                            <input type="number" step="0.01" min="0" max="100"
                                                   class="form-control @error('tax_percentage') is-invalid @enderror"
                                                   id="tax_percentage" name="tax_percentage"
                                                   value="{{ old('tax_percentage', 0) }}">
                                            <small class="form-text text-muted">
                                                0 si el cargo no lleva IVA. El monto de arriba es la base.
                                            </small>
                                            @error('tax_percentage')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>

                                        {{-- Diferir a cuotas: cada factura mensual
                                             incluirá una cuota hasta completar el cargo --}}
                                        <div class="form-group mb-2 text-left">
                                            <div class="form-check">
                                                <input type="checkbox" class="form-check-input" id="defer_charge"
                                                       {{ old('installments_total') ? 'checked' : '' }}>
                                                <label class="form-check-label" for="defer_charge">
                                                    Diferir a cuotas
                                                </label>
                                            </div>
                                        </div>
                                        <div class="form-group mb-3 text-left" id="installments_group"
                                             style="{{ old('installments_total') ? '' : 'display:none;' }}">
                                            <label for="installments_total">Número de cuotas (2 a 36):</label>
                                            <input type="number" min="2" max="36"
                                                   class="form-control @error('installments_total') is-invalid @enderror"
                                                   id="installments_total" name="installments_total"
                                                   value="{{ old('installments_total') }}">
                                            <small class="form-text text-muted">
                                                Cada factura mensual incluirá una cuota
                                                (la última ajusta el redondeo) hasta completar el valor.
                                            </small>
                                            @error('installments_total')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>
                                        <script>
                                            document.getElementById('defer_charge').addEventListener('change', function () {
                                                const group = document.getElementById('installments_group');
                                                const input = document.getElementById('installments_total');
                                                group.style.display = this.checked ? '' : 'none';
                                                if (!this.checked) input.value = '';
                                            });
                                        </script>
                                        <hr>
                                        <div class="form-group">
                                            <button type="submit" class="btn btn-success">Agregar cargo</button>
                                            <button type="button" class="btn btn-danger" data-bs-dismiss="modal">Cerrar</button>
                                        </div>

                                    </form>
                                </div>

                            </div>
                        </div>
                    </div>
                </div>
            </div>



            <div class="col-md-10 mt-2">

                <div class="card">
                    <div class="card-body">
                        <ul class="nav nav-tabs" id="contractTabs" role="tablist">
                            <li class="nav-item">
                                <a class="nav-link active" id="account-status-tab" data-toggle="tab" href="#account-status" role="tab" aria-controls="account-status" aria-selected="true">
                                    <i class="fas fa-file-invoice-dollar mr-1"></i> Estado de Cuenta
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" id="additional-charges-tab" data-toggle="tab" href="#additional-charges" role="tab" aria-controls="additional-charges" aria-selected="false">
                                    <i class="fas fa-plus-circle mr-1"></i> Cargos adicionales
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" id="operation-history-tab" data-toggle="tab" href="#operation-history" role="tab" aria-controls="operation-history" aria-selected="false">
                                    <i class="fas fa-tools mr-1"></i> Historial de Operaciones
                                </a>
                            </li>
                            <li class="nav-item">
                                <a class="nav-link" id="contract-comments-tab" data-toggle="tab" href="#contract-comments" role="tab" aria-controls="contract-comments" aria-selected="false">
                                    <i class="fas fa-comments mr-1"></i> Comentarios
                                    @if($comments->isNotEmpty())
                                        <span class="badge badge-secondary ml-1">{{ $comments->count() }}</span>
                                    @endif
                                </a>
                            </li>
                        </ul>

                        @php
                            // Color de badge según el estado (facturas/cargos)
                            $badgeFor = function ($status) {
                                $s = strtolower($status ?? '');
                                return match (true) {
                                    str_contains($s, 'pagad')   => 'success',
                                    str_contains($s, 'vencid')  => 'danger',
                                    str_contains($s, 'parcial') => 'warning',
                                    str_contains($s, 'riesgo')  => 'warning',
                                    str_contains($s, 'anul')    => 'secondary',
                                    str_contains($s, 'factur')  => 'primary',
                                    str_contains($s, 'pendiente') => 'info',
                                    default => 'light',
                                };
                            };

                            // Color de badge para estados de órdenes técnicas
                            $orderBadge = function ($status) {
                                return match ($status) {
                                    'Cerrada'       => 'success',
                                    'Prefinalizada' => 'primary',
                                    'Asignada'      => 'info',
                                    'Rechazada'     => 'danger',
                                    'Pendiente'     => 'warning',
                                    default         => 'secondary',
                                };
                            };
                        @endphp

                        <div class="tab-content pt-3" id="contractTabsContent">
                            <!-- Estado de Cuenta -->
                            <div class="tab-pane fade show active" id="account-status" role="tabpanel" aria-labelledby="account-status-tab">
                                {{-- Saldo a favor: dinero del cliente aún sin
                                     consumir (anticipos o excedentes de notas
                                     crédito). Se aplica solo a las próximas
                                     facturas. --}}
                                {{-- Se usa la forma de BLOQUE y no la corta de
                                     una sola línea: Blade empareja los bloques
                                     de PHP con una expresión no ávida, así que
                                     una forma corta seguida más abajo por el
                                     cierre de otro bloque se empareja con ESE y
                                     se traga como PHP crudo todo lo que hay en
                                     medio (la tabla de facturas dejaba de
                                     compilarse). Mezclar las dos formas en un
                                     mismo archivo rompe la vista.

                                     En este comentario no se nombran esas
                                     directivas con arroba: el emparejador corre
                                     antes de quitar los comentarios y las
                                     tomaría igual. --}}
                                @php
                                    $saldoAFavor = $contract->saldoAFavor();
                                @endphp
                                <div class="d-flex justify-content-between align-items-center flex-wrap mb-3">
                                    <div>
                                        @if($saldoAFavor > 0)
                                            <span class="badge badge-success p-2" style="font-size:.95rem;">
                                                <i class="fas fa-piggy-bank mr-1"></i>
                                                Saldo a favor: ${{ number_format($saldoAFavor, 2, ',', '.') }}
                                            </span>
                                            <a href="{{ route('advance.movements', $contract) }}" class="ml-1">ver movimientos</a>
                                        @endif
                                    </div>
                                    <div>
                                        {{-- Facturar solo este contrato, sin lanzar la corrida
                                             de toda la sucursal. Pasa por el mismo generador,
                                             así que la factura sale idéntica a las del lote.

                                             Va con confirmación porque gasta un consecutivo:
                                             si la factura es electrónica, ese número es de un
                                             rango autorizado por la DIAN y no se recupera. --}}
                                        @can('invoices.generate')
                                            <form method="POST" action="{{ route('contracts.invoice', $contract) }}"
                                                  class="d-inline"
                                                  onsubmit="return confirm('Se generará la factura del período actual para este contrato. Gasta un consecutivo y no se puede deshacer (solo anular). ¿Continuar?');">
                                                @csrf
                                                <button class="btn btn-primary btn-sm">
                                                    <i class="fas fa-file-invoice-dollar mr-1"></i> Generar factura del mes
                                                </button>
                                            </form>
                                        @endcan
                                        @can('payments.create')
                                            <a href="{{ route('advance.create', $contract) }}" class="btn btn-success btn-sm">
                                                <i class="fas fa-piggy-bank mr-1"></i> Recibir pago por adelantado
                                            </a>
                                        @endcan
                                    </div>
                                </div>

                                {{-- Resumen: saldo pendiente del contrato --}}
                                <div class="row mb-3">
                                    <div class="col-sm-4">
                                        <div class="info-box mb-0">
                                            <span class="info-box-icon bg-info"><i class="fas fa-file-invoice"></i></span>
                                            <div class="info-box-content">
                                                <span class="info-box-text">Facturas</span>
                                                <span class="info-box-number">{{ $invoices->count() }}</span>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-sm-4">
                                        <div class="info-box mb-0">
                                            <span class="info-box-icon bg-danger"><i class="fas fa-hand-holding-usd"></i></span>
                                            <div class="info-box-content">
                                                <span class="info-box-text">Saldo pendiente</span>
                                                <span class="info-box-number">${{ number_format($contract->outstandingBalance(), 2) }}</span>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-sm-4">
                                        <div class="info-box mb-0">
                                            <span class="info-box-icon bg-warning"><i class="fas fa-exclamation-triangle"></i></span>
                                            <div class="info-box-content">
                                                <span class="info-box-text">Facturas vencidas</span>
                                                <span class="info-box-number">{{ $invoices->filter(fn($i) => str_contains(strtolower($i->status ?? ''), 'vencid'))->count() }}</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="table-responsive">
                                    <table class="table table-hover table-sm w-100" id="invoicesTable">
                                        <thead class="thead-light">
                                            <tr>
                                                <th>Factura</th>
                                                <th>Mes</th>
                                                <th class="text-right">Total</th>
                                                <th class="text-right">Saldo</th>
                                                <th>Estado</th>
                                                <th class="text-center">Acciones</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($invoices as $invoice)
                                                @php
                                                    // Retenciones que ayudaron a saldar esta factura
                                                    $retenido = (float) $invoice->retentions->sum('amount');
                                                @endphp
                                                <tr>
                                                    <td>{{ $invoice->displayNumber() }}</td>
                                                    <td>{{ $invoice->billed_month_name }}</td>
                                                    <td class="text-right">
                                                        ${{ number_format($invoice->total, 2) }}
                                                        @if($retenido > 0)
                                                            {{-- Sin esta línea, la factura aparece
                                                                 pagada con un pago menor al total y
                                                                 parece un descuadre. --}}
                                                            <small class="d-block text-info"
                                                                   title="{{ $invoice->retentions->pluck('descripcion')->implode(' · ') }}">
                                                                Retenido ${{ number_format($retenido, 2) }}
                                                            </small>
                                                        @endif
                                                    </td>
                                                    <td class="text-right">${{ number_format($invoice->pending_invoice_amount, 2) }}</td>
                                                    <td><span class="badge badge-{{ $badgeFor($invoice->status) }}">{{ $invoice->status }}</span></td>
                                                    <td class="text-center text-nowrap">
                                                        <a href="{{ route('invoices.show', $invoice->id) }}"
                                                           class="btn btn-outline-info btn-sm" title="Ver factura">
                                                            <i class="fas fa-eye"></i>
                                                        </a>
                                                        {{-- Corregir la factura con una nota crédito o
                                                             débito: solo si se tiene el permiso --}}
                                                        @can('notes.create')
                                                            @if($invoice->status !== \App\Billing\Enums\InvoiceStatus::Anulada->value)
                                                                <a href="{{ route('notes.create', ['invoice' => $invoice->id]) }}"
                                                                   class="btn btn-outline-warning btn-sm"
                                                                   title="Emitir nota crédito o débito">
                                                                    <i class="fas fa-file-invoice"></i>
                                                                </a>
                                                            @endif
                                                        @endcan
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <!-- Cargos adicionales -->
                            <div class="tab-pane fade" id="additional-charges" role="tabpanel" aria-labelledby="additional-charges-tab">
                                <div class="table-responsive">
                                    <table class="table table-hover table-sm w-100" id="chargesTable">
                                        <thead class="thead-light">
                                            <tr>
                                                <th>Concepto</th>
                                                <th class="text-right">Valor</th>
                                                <th>Cuotas</th>
                                                <th>Estado</th>
                                                <th>Fecha de creación</th>
                                                <th>Creado por</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($additionalCharges as $addionalChrage)
                                                <tr>
                                                    <td>{{ $addionalChrage->description }}</td>
                                                    <td class="text-right">${{ number_format($addionalChrage->amount, 2) }}</td>

                                                    {{-- Progreso de cuotas de cargos diferidos --}}
                                                    <td data-order="{{ $addionalChrage->installments_total ?? 0 }}">
                                                        @if($addionalChrage->isDeferred())
                                                            <span class="badge badge-info">
                                                                {{ $addionalChrage->installments_billed }}/{{ $addionalChrage->installments_total }}
                                                                (${{ number_format($addionalChrage->installmentAmount(), 2) }} c/u)
                                                            </span>
                                                        @else
                                                            <span class="badge badge-light border">Contado</span>
                                                        @endif
                                                    </td>

                                                    <td><span class="badge badge-{{ $badgeFor($addionalChrage->status) }}">{{ $addionalChrage->status }}</span></td>
                                                    <td data-order="{{ $addionalChrage->created_at?->timestamp }}">{{ $addionalChrage->created_at?->format('Y-m-d H:i') }}</td>
                                                    <td>{{ $addionalChrage->user?->name ?? '—' }} {{ $addionalChrage->user?->last_name ?? '' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>

                            <!-- Historial de Operaciones -->
                            <div class="tab-pane fade" id="operation-history" role="tabpanel" aria-labelledby="operation-history-tab">
                                <div class="table-responsive">
                                    <table class="table table-hover table-sm w-100" id="ordersTable">
                                        <thead class="thead-light">
                                            <tr>
                                                <th>N.º</th>
                                                <th>Tipo</th>
                                                <th>Detalle</th>
                                                <th>Comentario inicial</th>
                                                <th>Técnico asignado</th>
                                                <th>Fecha de creación</th>
                                                <th>Creada por</th>
                                                <th>Estado</th>
                                                <th class="text-center">Detalles</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($technicalOrders as $technicalOrder)
                                                <tr>
                                                    <td>{{ $technicalOrder->id }}</td>
                                                    <td>{{ $technicalOrder->type }}</td>
                                                    <td>{{ $technicalOrder->detail }}</td>
                                                    <td>{{ \Illuminate\Support\Str::limit($technicalOrder->initial_comment, 40) ?: '—' }}</td>
                                                    <td>{{ $technicalOrder->assignedUser?->name ?? '—' }} {{ $technicalOrder->assignedUser?->last_name ?? '' }}</td>
                                                    <td data-order="{{ $technicalOrder->created_at?->timestamp }}">{{ $technicalOrder->created_at?->format('Y-m-d H:i') }}</td>
                                                    <td>{{ $technicalOrder->createdBy?->name ?? 'Sistema' }} {{ $technicalOrder->createdBy?->last_name ?? '' }}</td>
                                                    <td><span class="badge badge-{{ $orderBadge($technicalOrder->status) }}">{{ $technicalOrder->status }}</span></td>
                                                    <td class="text-center nowrap">
                                                        <button type="button" class="btn btn-outline-primary btn-sm" data-toggle="modal" data-target="#detailModal{{ $technicalOrder->id }}" title="Ver detalles">
                                                            <i class="fas fa-eye"></i>
                                                        </button>
                                                        @if($technicalOrder->status === 'Cerrada')
                                                            <button type="button" class="btn btn-outline-danger btn-sm"
                                                                    data-pdf-url="{{ route('technicals_orders.pdf', $technicalOrder->id) }}"
                                                                    title="Ver PDF">
                                                                <i class="fas fa-file-pdf"></i>
                                                            </button>
                                                        @endif
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>

                                {{-- Modales de detalle FUERA de la tabla: DataTables
                                     reordena/pagina las filas y arrastraría los modales
                                     con ellas. Reutilizan el parcial de la orden. --}}
                                @foreach($technicalOrders as $technicalOrder)
                                    <div class="modal fade" id="detailModal{{ $technicalOrder->id }}" tabindex="-1" role="dialog" aria-hidden="true">
                                        <div class="modal-dialog modal-lg" role="document">
                                            <div class="modal-content">
                                                <div class="modal-header">
                                                    <h5 class="modal-title">Detalles de la orden {{ $technicalOrder->id }}</h5>
                                                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                                                        <span aria-hidden="true">&times;</span>
                                                    </button>
                                                </div>
                                                <div class="modal-body">
                                                    @include('gestisp.technicals_orders.partials.order_details', ['technical_order' => $technicalOrder])
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cerrar</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>

                            <!-- Comentarios sobre el Contrato -->
                            <div class="tab-pane fade" id="contract-comments" role="tabpanel" aria-labelledby="contract-comments-tab">
                                {{-- Formulario para agregar un comentario --}}
                                <form action="{{ route('contractComments.store', $contract) }}" method="POST" class="mb-4">
                                    @csrf
                                    <div class="form-group">
                                        <label for="comment-body" class="font-weight-bold">
                                            <i class="fas fa-comment-medical mr-1"></i> Nuevo comentario
                                        </label>
                                        <textarea name="body" id="comment-body" rows="3"
                                                  class="form-control @error('body') is-invalid @enderror"
                                                  maxlength="2000"
                                                  placeholder="Escribe una nota interna sobre el contrato (acuerdos, incidencias, recordatorios...)">{{ old('body') }}</textarea>
                                        @error('body')
                                            <span class="invalid-feedback">{{ $message }}</span>
                                        @enderror
                                    </div>
                                    <button type="submit" class="btn btn-primary">
                                        <i class="fas fa-paper-plane mr-1"></i> Agregar comentario
                                    </button>
                                </form>

                                <div class="table-responsive">
                                    <table class="table table-hover table-sm w-100" id="commentsTable">
                                        <thead class="thead-light">
                                            <tr>
                                                <th style="width: 160px;">Fecha</th>
                                                <th style="width: 180px;">Autor</th>
                                                <th>Comentario</th>
                                                <th class="text-center" style="width: 80px;">Acción</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach($comments as $comment)
                                                <tr>
                                                    <td data-order="{{ $comment->created_at?->timestamp }}">{{ $comment->created_at?->format('Y-m-d H:i') }}</td>
                                                    <td>{{ $comment->user?->name ?? 'Sistema' }} {{ $comment->user?->last_name ?? '' }}</td>
                                                    <td style="white-space: pre-line;">{{ $comment->body }}</td>
                                                    <td class="text-center">
                                                        <form action="{{ route('contractComments.destroy', $comment) }}" method="POST"
                                                              onsubmit="return confirm('¿Eliminar este comentario?');">
                                                            @csrf
                                                            @method('DELETE')
                                                            <button type="submit" class="btn btn-outline-danger btn-sm" title="Eliminar">
                                                                <i class="fas fa-trash"></i>
                                                            </button>
                                                        </form>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>

        </div>

        {{-- Visor de PDF de la orden en la misma página --}}
        @include('gestisp.technicals_orders.partials.pdf_viewer_modal')

@endsection

@section('css')
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.6/css/dataTables.bootstrap4.min.css">
    @include('gestisp.partials.leaflet-styles')
    <style>
        /* El selector de caja NAP con buscador (Select2) con la misma
           altura, borde y esquinas que los demás campos del modal. */
        #editTechnicalData .select2-container--default .select2-selection--single {
            height: calc(2.25rem + 2px);
            border: 1px solid #ced4da;
            border-radius: .25rem;
        }
        #editTechnicalData .select2-container--default .select2-selection--single .select2-selection__rendered {
            line-height: 2.25rem;
            padding-left: .75rem;
            color: #495057;
        }
        #editTechnicalData .select2-container--default .select2-selection--single .select2-selection__arrow {
            height: 2.25rem;
        }
        #editTechnicalData .select2-search__field { border-radius: .25rem; }
    </style>
@endsection

@section('js')
    {{-- ---------- El contrato en PDF ---------- --}}
    <script>
        (function () {
            const modal = document.getElementById('contratoPdfModal');
            const visor = document.getElementById('contratoPdfVisor');
            const url = @json(route('contracts.pdf', $contract));

            // Se carga al abrir y se suelta al cerrar: así no quedan tres
            // páginas de PDF ocupando memoria en una ficha que se deja
            // abierta toda la mañana.
            modal.addEventListener('show.bs.modal', () => { visor.src = url; });
            modal.addEventListener('hidden.bs.modal', () => { visor.src = ''; });

            document.getElementById('contratoPdfImprimir').addEventListener('click', function () {
                if (visor.contentWindow) {
                    visor.contentWindow.focus();
                    visor.contentWindow.print();
                }
            });

            @if(session('abrir_contrato_pdf'))
                // Recién creado: se enseña sin que haya que buscarlo.
                window.addEventListener('load', function () {
                    new bootstrap.Modal(modal).show();
                });
            @endif
        })();
    </script>


    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap4.min.js"></script>
    @include('gestisp.partials.leaflet-script')
    <script>
        // Mostrar automáticamente el modal si existe un mensaje de éxito o error
        @if(session('success'))
        var successModal = new bootstrap.Modal(document.getElementById('successModal'));
        successModal.show();
        @endif

        @if(session('error'))
        var errorModal = new bootstrap.Modal(document.getElementById('errorModal'));
        errorModal.show();
        @endif

        /* ============================================================
           Caja NAP -> puertos disponibles

           Los puertos viajan con la página en lugar de pedirse por AJAX
           al cambiar de caja: son pocos por caja y así el selector
           responde al instante, incluso si la red está lenta.

           Solo se ofrecen los puertos LIBRES; el que ya tiene este
           contrato se incluye aparte para que no desaparezca al abrir
           el formulario, y los dañados se excluyen siempre.
           ============================================================ */
        (function () {
            {{-- El array se arma aquí y no dentro de la directiva json:
                 Blade corta el argumento de una directiva en el primer
                 paréntesis que cree de cierre sin contar los corchetes,
                 y una expresión con arrays anidados compila partida.
                 (Tampoco se nombran directivas con arroba dentro de un
                 comentario: Blade las compila igual.) --}}
            @php
                $puertosPorCaja = $napBoxes->mapWithKeys(fn ($caja) => [
                    $caja->id => $caja->ports
                        ->filter(fn ($p) => $p->estaDisponible() || $p->id === $contract->nap_port_id)
                        ->map(fn ($p) => [
                            'id' => $p->id,
                            'numero' => $p->number,
                            'propio' => $p->id === $contract->nap_port_id,
                        ])
                        ->values(),
                ]);
            @endphp

            const puertosPorCaja = {!! $puertosPorCaja->toJson() !!};

            const puertoActual = @json($contract->nap_port_id);

            const selCaja = document.getElementById('napBoxSelect');
            const selPuerto = document.getElementById('napPortSelect');

            if (!selCaja || !selPuerto) {
                return;
            }

            function llenarPuertos() {
                const puertos = puertosPorCaja[selCaja.value] || [];

                selPuerto.innerHTML = '<option value="">Sin puerto</option>';

                puertos.forEach(function (p) {
                    const opcion = document.createElement('option');
                    opcion.value = p.id;
                    opcion.textContent = 'Puerto ' + p.numero + (p.propio ? ' (actual)' : '');
                    opcion.selected = (p.id === puertoActual);
                    selPuerto.appendChild(opcion);
                });

                // Sin caja no hay puerto que elegir: se deshabilita en
                // vez de dejar un desplegable vacío que confunde.
                selPuerto.disabled = (selCaja.value === '');

                if (selCaja.value !== '' && puertos.length === 0) {
                    const aviso = document.createElement('option');
                    aviso.value = '';
                    aviso.textContent = 'Esta caja no tiene puertos libres';
                    aviso.disabled = true;
                    selPuerto.appendChild(aviso);
                }
            }

            // Buscador dentro del desplegable: con muchas cajas, bajar la
            // lista entera no es práctico. `dropdownParent` es obligatorio
            // dentro de un modal: sin él el buscador no recibe el foco.
            // Se escucha con jQuery porque Select2 avisa el cambio con un
            // evento de jQuery, que un addEventListener nativo no oye.
            $(selCaja).select2({
                width: '100%',
                dropdownParent: $('#editTechnicalData'),
                language: { noResults: () => 'Ninguna caja coincide' },
            }).on('change', llenarPuertos);
            llenarPuertos();
        })();

        /* ============================================================
           Cajas NAP cercanas a la vivienda

           Responde "¿a qué caja conecto a este cliente?" sin salir de
           la ficha. Se pide bajo demanda: la ocupación se calcula en el
           momento y no tiene sentido pagarla en cada visita a la ficha
           cuando solo interesa mientras hay una instalación en curso.
           ============================================================ */
        $(function () {
            const $boton = $('#btnCajasCercanas');

            if ($boton.length === 0) {
                return;
            }

            const $destino = $('#cajasCercanas');

            function escapar(valor) {
                return $('<div>').text(valor == null ? '' : valor).html();
            }

            $boton.on('click', function () {
                $boton.prop('disabled', true)
                    .html('<span class="spinner-border spinner-border-sm"></span> Buscando…');

                fetch("{{ route('contracts.nearby_naps', $contract->id) }}")
                    .then(function (respuesta) {
                        return respuesta.ok ? respuesta.json() : Promise.reject(respuesta.status);
                    })
                    .then(function (datos) {
                        if (!datos.sugerencias.length) {
                            $destino.html(
                                '<div class="alert alert-warning py-2 mb-0 small">' +
                                'No hay cajas NAP documentadas a menos de 1 km de esta vivienda. ' +
                                'Puede que la zona no esté cargada en el módulo de redes.' +
                                '</div>'
                            );
                            return;
                        }

                        let filas = '';

                        datos.sugerencias.forEach(function (caja) {
                            const puerto = caja.puerto_sugerido
                                ? '<span class="badge badge-success">Puerto ' + caja.puerto_sugerido + '</span>'
                                : '<span class="badge badge-danger">Sin cupo</span>';

                            filas += '<tr>' +
                                '<td><a href="' + caja.url + '">' + escapar(caja.caja) + '</a>' +
                                (caja.zona ? '<br><small class="text-muted">' + escapar(caja.zona) + '</small>' : '') +
                                '</td>' +
                                '<td>' + escapar(caja.distancia) + '</td>' +
                                '<td>' + caja.libres + ' / ' + caja.capacidad + '</td>' +
                                '<td>' + puerto + '</td>' +
                                '</tr>';
                        });

                        $destino.html(
                            '<div class="table-responsive">' +
                            '<table class="table table-sm table-bordered mb-0">' +
                            '<thead class="thead-light"><tr>' +
                            '<th>Caja</th><th>Distancia</th><th>Libres</th><th>Sugerido</th>' +
                            '</tr></thead><tbody>' + filas + '</tbody></table></div>' +
                            '<small class="text-muted">La distancia es en línea recta: confírmela con el recorrido real de la fibra.</small>'
                        );
                    })
                    .catch(function () {
                        $destino.html('<div class="alert alert-danger py-2 mb-0 small">No se pudieron consultar las cajas cercanas.</div>');
                    })
                    .finally(function () {
                        $boton.prop('disabled', false).html('<i class="fas fa-box"></i> Ver cajas NAP cercanas');
                    });
            });
        });

        // DataTables de las pestañas del contrato
        $(function () {
            const opciones = function (extra) {
                return Object.assign({
                    language: { url: 'https://cdn.datatables.net/plug-ins/1.13.6/i18n/es-ES.json' },
                    pageLength: 10,
                    lengthMenu: [[10, 25, 50, -1], [10, 25, 50, 'Todos']],
                    columnDefs: [{ defaultContent: '—', targets: '_all' }],
                }, extra || {});
            };

            $('#invoicesTable').DataTable(opciones({ order: [[0, 'desc']] }));
            $('#chargesTable').DataTable(opciones({ order: [[4, 'desc']] }));
            $('#ordersTable').DataTable(opciones({
                order: [[5, 'desc']],
                columnDefs: [{ orderable: false, targets: 8 }, { defaultContent: '—', targets: '_all' }],
            }));
            $('#commentsTable').DataTable(opciones({
                order: [[0, 'desc']],
                columnDefs: [{ orderable: false, targets: 3 }, { defaultContent: '—', targets: '_all' }],
            }));

            // Las tablas ocultas (pestañas inactivas) calculan mal el
            // ancho de columna hasta que se muestran: se reajustan al
            // abrir cada pestaña.
            $('a[data-toggle="tab"]').on('shown.bs.tab', function () {
                $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust();
            });

            // Visor de PDF: abre el comprobante de la orden en el modal
            $(document).on('click', '[data-pdf-url]', function () {
                var url = $(this).data('pdf-url');
                $('#pdfViewerFrame').attr('src', url);
                $('#pdfViewerDownload').attr('href', url);
                $('#pdfViewerModal').modal('show');
            });

            $('#pdfViewerModal').on('hidden.bs.modal', function () {
                $('#pdfViewerFrame').attr('src', '');
            });

            /* ============================================================
               DIAGNÓSTICO DE LA CONEXIÓN

               Va aparte del resto de la ficha porque consulta el
               Mikrotik: si el router no responde, se dice ahí mismo y
               el contrato sigue abriéndose con normalidad.
               ============================================================ */
            const $diag = $('#diagnosticoConexion');

            fetch($diag.data('url'))
                .then(r => r.ok ? r.json() : Promise.reject(r.status))
                .then(pintarDiagnostico)
                .catch(function () {
                    $diag.html(
                        '<div class="alert alert-light border py-2 mb-0">' +
                        '<i class="fas fa-plug text-muted"></i> No se pudo obtener el estado de la conexión.' +
                        '</div>'
                    );
                });

            function pintarDiagnostico(datos) {
                if (!datos.pppoe && !datos.ont && !datos.nap) {
                    $diag.html(
                        '<div class="alert alert-light border py-2 mb-0">' +
                        '<i class="fas fa-info-circle text-muted"></i> ' +
                        'Este contrato no tiene ONT ni cuenta PPPoE vinculada.' +
                        '</div>'
                    );
                    return;
                }

                $diag.html(
                    '<div class="row">' +
                    bloquePppoe(datos.pppoe) +
                    bloqueOnt(datos.ont) +
                    bloqueNap(datos.nap) +
                    '</div>'
                );
            }

            /* La caja no dice si el cliente está caído, dice a quién
               MÁS se lleva por delante si el problema es de la caja.
               Por eso se muestra cuántos clientes comparten la caja y
               de qué puerto PON cuelga: con eso se decide si se manda
               un técnico o se revisa el equipo del cliente. */
            function bloqueNap(n) {
                if (!n) {
                    return '';
                }

                let cuerpo = '<div><strong>' + escapar(n.caja) + '</strong>';
                cuerpo += ' <span class="badge badge-light border">Puerto ' + n.puerto + '</span>';
                if (n.nombre) {
                    cuerpo += ' <small class="text-muted">' + escapar(n.nombre) + '</small>';
                }
                cuerpo += '</div>';

                if (n.direccion) {
                    cuerpo += '<div class="text-muted small">' + escapar(n.direccion) + '</div>';
                }

                cuerpo += '<div class="mt-1">Ocupación: <strong>' + n.porcentaje + '%</strong> ' +
                    '<small class="text-muted">(' + n.ocupados + ' de ' + n.capacidad + ')</small></div>';

                if (n.otros_clientes > 0) {
                    cuerpo += '<div class="small text-muted">' +
                        'Otros <strong>' + n.otros_clientes + '</strong> cliente(s) dependen de esta caja.' +
                        '</div>';
                }

                if (n.puerto_pon) {
                    cuerpo += '<div class="small text-muted">PON ' + escapar(n.puerto_pon) +
                        (n.olt ? ' · ' + escapar(n.olt) : '') + '</div>';
                }

                cuerpo += '<a href="' + n.url + '" class="btn btn-xs btn-outline-secondary mt-2">' +
                    '<i class="fas fa-box"></i> Ver la caja</a>';

                return tarjeta('Caja NAP', 'info', cuerpo);
            }

            function bloquePppoe(p) {
                if (!p) {
                    return tarjeta('Cuenta PPPoE', 'secondary',
                        '<span class="text-muted">Sin cuenta vinculada</span>');
                }

                let cuerpo = '<div><strong>' + escapar(p.usuario) + '</strong>';
                cuerpo += ' <small class="text-muted">' + escapar(p.perfil || '') + '</small></div>';

                // Deshabilitada = cortada a propósito. Es la primera
                // explicación que hay que descartar antes de culpar a
                // la red.
                if (!p.habilitada) {
                    cuerpo += '<div class="mt-1"><span class="badge badge-danger">Cuenta deshabilitada</span> ' +
                        '<small class="text-muted">corte administrativo</small></div>';
                }

                if (!p.consulta_ok) {
                    cuerpo += '<div class="mt-1 text-muted"><i class="fas fa-exclamation-triangle"></i> ' +
                        escapar(p.mensaje || 'No se pudo consultar el router') + '</div>';
                    return tarjeta('Cuenta PPPoE', 'secondary', cuerpo);
                }

                if (p.conectada) {
                    cuerpo += '<div class="mt-1"><span class="badge badge-success">Conectada</span></div>';

                    if (p.ip) {
                        // La IP es un enlace: desde aquí se entra a
                        // administrar el equipo del cliente.
                        cuerpo += '<div class="mt-1"><i class="fas fa-network-wired text-muted"></i> ' +
                            '<a href="http://' + encodeURIComponent(p.ip) + '" target="_blank" rel="noopener">' +
                            escapar(p.ip) + ' <i class="fas fa-external-link-alt small"></i></a></div>';
                    }

                    if (p.uptime) {
                        cuerpo += '<div><i class="fas fa-clock text-muted"></i> Conectada hace ' + escapar(p.uptime) + '</div>';
                    }
                } else {
                    cuerpo += '<div class="mt-1"><span class="badge badge-danger">Sin conexión</span></div>';
                }

                return tarjeta('Cuenta PPPoE', p.conectada ? 'success' : 'danger', cuerpo);
            }

            function bloqueOnt(o) {
                if (!o) {
                    return tarjeta('ONT', 'secondary',
                        '<span class="text-muted">Sin ONT vinculada</span>');
                }

                let cuerpo = '<div><code>' + escapar(o.sn) + '</code></div>';
                cuerpo += '<div class="text-muted small">' + escapar(o.olt || '') + ' · ' + escapar(o.ubicacion) + '</div>';

                if (!o.habilitada) {
                    cuerpo += '<div class="mt-1"><span class="badge badge-danger">ONT deshabilitada</span></div>';
                }

                cuerpo += '<div class="mt-1"><span class="badge badge-' + (o.en_linea ? 'success' : 'danger') + '">' +
                    (o.en_linea ? 'En línea' : 'Fuera de línea') + '</span></div>';

                if (o.potencia !== null) {
                    cuerpo += '<div class="mt-1"><i class="fas fa-signal text-muted"></i> ' +
                        '<span class="badge badge-' + o.banda_color + '">' +
                        Number(o.potencia).toFixed(2) + ' dBm</span> ' +
                        '<small class="text-muted">' + escapar(o.banda_etiqueta || '') + '</small></div>';
                }

                if (o.medida) {
                    cuerpo += '<div class="text-muted small mt-1">Última lectura ' + escapar(o.medida) + '</div>';
                }

                return tarjeta('ONT', o.en_linea ? 'success' : 'danger', cuerpo);
            }

            function tarjeta(titulo, color, cuerpo) {
                return '<div class="col-md-6 mb-2">' +
                    '<div class="card card-outline card-' + color + ' mb-0">' +
                    '  <div class="card-header py-1"><strong>' + titulo + '</strong></div>' +
                    '  <div class="card-body py-2">' + cuerpo + '</div>' +
                    '</div></div>';
            }

            function escapar(v) {
                return $('<div>').text(v == null ? '' : v).html();
            }
        });
    </script>
@endsection
