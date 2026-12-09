<?php

namespace App\Dominio\Plantillas;

use Illuminate\Support\Facades\DB;
use Mustache\Engine;
use Mustache\Exception as MustacheException;
use Mustache\Parser;
use Mustache\Tokenizer;

/**
 * Motor de plantillas (ADR-009): Mustache sin lógica, sin IA.
 *  - Validación contra el catálogo de variables del tipo (notif.variables), CA-K04.
 *  - Sin escape HTML al generar mensajes de WhatsApp; la vista previa del panel escapa al mostrar.
 *  - Sin parciales, herencia, cambio de delimitadores, pragmas, lambdas ni nombres dinámicos.
 */
class MotorPlantillas
{
    /** Etiquetas permitidas. Todo lo demás (parciales, herencia, pragmas, delimitadores, bloques) se rechaza. */
    private const PERMITIDAS = [
        Tokenizer::T_TEXT, Tokenizer::T_ESCAPED, Tokenizer::T_UNESCAPED, Tokenizer::T_UNESCAPED_2,
        Tokenizer::T_SECTION, Tokenizer::T_INVERTED, Tokenizer::T_COMMENT,
    ];

    /** Largo máximo de un mensaje de WhatsApp. */
    public const MAX_CARACTERES = 4096;

    private ?Engine $engine = null;

    /**
     * Devuelve la lista de errores (vacía si es válida) del cuerpo y del fragmento de lote de una plantilla.
     *
     * @return list<string>
     */
    public function validar(string $tipo, string $cuerpo, ?string $fragmentoLote = null): array
    {
        $catalogo = $this->catalogo($tipo);
        if ($catalogo === []) {
            return ["El tipo de notificación «{$tipo}» no tiene variables definidas."];
        }
        if (trim($cuerpo) === '') {
            return ['La plantilla no puede estar vacía.'];
        }
        if (mb_strlen($cuerpo) > self::MAX_CARACTERES || mb_strlen((string) $fragmentoLote) > self::MAX_CARACTERES) {
            return ['La plantilla supera los '.self::MAX_CARACTERES.' caracteres (límite de WhatsApp).'];
        }

        $errores = $this->validarTexto($cuerpo, $catalogo, 'Plantilla');

        if ($fragmentoLote !== null && trim($fragmentoLote) !== '') {
            $campos = $catalogo['detalle_lotes']->campos ?? $catalogo['lotes']->campos ?? [];
            $catalogoLote = [];
            foreach ($campos as $c) {
                $catalogoLote[$c] = (object) ['nombre' => $c, 'es_lista' => false, 'campos' => []];
            }
            $errores = array_merge($errores, $this->validarTexto($fragmentoLote, $catalogoLote, 'Fragmento de lote'));
        }

        return $errores;
    }

    /**
     * Genera el texto final. $datos usa los nombres del catálogo; si hay fragmento de lote y $datos['lotes'],
     * arma {{detalle_lotes}} (un lote tras otro, separados por salto de línea).
     */
    public function renderizar(string $cuerpo, ?string $fragmentoLote, array $datos): string
    {
        $datos = $this->soloEscalares($datos);
        if ($fragmentoLote !== null && trim($fragmentoLote) !== '' && isset($datos['lotes']) && is_array($datos['lotes'])) {
            $datos['detalle_lotes'] = implode("\n", array_map(
                fn ($lote) => $this->engine()->render($fragmentoLote, (array) $lote), $datos['lotes']));
        }

        return $this->engine()->render($cuerpo, $datos);
    }

    /** Datos de ejemplo del catálogo (para la vista previa), con dos lotes ficticios si el tipo tiene lotes. */
    public function datosEjemplo(string $tipo): array
    {
        $datos = [];
        foreach ($this->catalogo($tipo) as $nombre => $v) {
            if (! $v->es_lista) {
                $datos[$nombre] = $v->ejemplo ?? '';
            }
        }
        if (isset($this->catalogo($tipo)['lotes'])) {
            $datos['lotes'] = [
                ['lote' => 'H5', 'variedad' => 'AUTUMN CRISP', 'jabas' => '400', 'parihuelas' => '8'],
                ['lote' => 'H8', 'variedad' => 'AUTUMN CRISP', 'jabas' => '100', 'parihuelas' => '2'],
            ];
        }

        return $datos;
    }

    /** @return array<string, object{nombre:string, es_lista:bool, campos:list<string>, ejemplo:?string}> */
    public function catalogo(string $tipo): array
    {
        $catalogo = [];
        foreach (DB::table('notif.variables')->where('tipo_codigo', $tipo)->get() as $v) {
            $v->campos = $v->campos === null || $v->campos === '{}' ? [] : explode(',', trim($v->campos, '{}'));
            $catalogo[$v->nombre] = $v;
        }

        return $catalogo;
    }

    /** @return list<string> */
    private function validarTexto(string $texto, array $catalogo, string $donde): array
    {
        // El tokenizador aplica el cambio de delimitadores y los pragmas sin dejar rastro en el árbol:
        // se rechazan antes de analizar (junto con parciales, herencia y bloques).
        if (preg_match('/\{\{\s*([=%<>$])/', $texto, $m)) {
            return ["{$donde}: la etiqueta «{{{$m[1]}…}}» no está permitida (solo variables y secciones)."];
        }

        try {
            $arbol = (new Parser)->parse((new Tokenizer)->scan($texto));
        } catch (MustacheException $e) {
            return ["{$donde}: ".$this->traducirError($e->getMessage())];
        }

        $errores = [];
        $this->recorrer($arbol, $catalogo, [], $donde, $errores);

        return array_values(array_unique($errores));
    }

    /**
     * @param  list<string>  $camposLista  campos de los elementos de las listas abiertas (pila de contexto)
     * @param  list<string>  $errores
     */
    private function recorrer(array $nodos, array $catalogo, array $camposLista, string $donde, array &$errores): void
    {
        foreach ($nodos as $nodo) {
            $tipoNodo = $nodo[Tokenizer::TYPE];
            if ($tipoNodo === Tokenizer::T_TEXT || $tipoNodo === Tokenizer::T_COMMENT) {
                continue;
            }
            if (! in_array($tipoNodo, self::PERMITIDAS, true)) {
                $errores[] = "{$donde}: la etiqueta «{{{$tipoNodo}…}}» no está permitida (solo variables y secciones).";

                continue;
            }

            $nombre = trim((string) ($nodo[Tokenizer::NAME] ?? ''));
            $esSeccion = in_array($tipoNodo, [Tokenizer::T_SECTION, Tokenizer::T_INVERTED], true);
            $conocida = $nombre === '.' ? $camposLista !== [] : (isset($catalogo[$nombre]) || in_array($nombre, $camposLista, true));

            if (str_contains($nombre, '.') && $nombre !== '.') {
                $errores[] = "{$donde}: «{$nombre}» no está permitida (sin nombres con punto).";
            } elseif (! $conocida) {
                $errores[] = "{$donde}: la variable «{$nombre}» no existe para este tipo de notificación.";
            } elseif (! $esSeccion && isset($catalogo[$nombre]) && $catalogo[$nombre]->es_lista) {
                $errores[] = "{$donde}: «{$nombre}» es una lista; úsala como sección {{#{$nombre}}}…{{/{$nombre}}}.";
            }

            if ($esSeccion) {
                $interior = $camposLista;
                if (isset($catalogo[$nombre]) && $catalogo[$nombre]->es_lista) {
                    $interior = array_merge($interior, $catalogo[$nombre]->campos);
                }
                $this->recorrer($nodo[Tokenizer::NODES] ?? [], $catalogo, $interior, $donde, $errores);
            }
        }
    }

    /**
     * Deja solo texto, números, booleanos y listas de esos valores: Mustache ejecutaría closures y métodos de
     * objetos que llegaran en los datos.
     */
    private function soloEscalares(array $datos, int $nivel = 0): array
    {
        $limpio = [];
        foreach ($datos as $clave => $valor) {
            if ($valor === null || is_scalar($valor)) {
                $limpio[$clave] = $valor;
            } elseif (is_array($valor) && $nivel < 2) {
                $limpio[$clave] = $this->soloEscalares($valor, $nivel + 1);
            } elseif ($valor instanceof \Stringable && ! $valor instanceof \Closure) {
                $limpio[$clave] = (string) $valor;
            } else {
                throw new \InvalidArgumentException("Dato no permitido en la plantilla: «{$clave}».");
            }
        }

        return $limpio;
    }

    private function traducirError(string $mensaje): string
    {
        return match (true) {
            str_contains($mensaje, 'Unclosed section'), str_contains($mensaje, 'Missing closing tag')
                => 'hay una sección sin cerrar ('.$this->extraerNombre($mensaje).').',
            str_contains($mensaje, 'Unexpected closing tag') => 'hay un cierre de sección sin apertura ('.$this->extraerNombre($mensaje).').',
            str_contains($mensaje, 'Nesting error') => 'las secciones están mal anidadas ('.$this->extraerNombre($mensaje).').',
            default => "sintaxis inválida ({$mensaje}).",
        };
    }

    private function extraerNombre(string $mensaje): string
    {
        if (preg_match('/"([^"]+)"/', $mensaje, $m) || preg_match('/tag:\s*\/?([\w.]+)/', $mensaje, $m)) {
            return $m[1];
        }

        return 'revisa las llaves';
    }

    private function engine(): Engine
    {
        return $this->engine ??= new Engine([
            'escape' => fn ($valor) => (string) $valor,   // WhatsApp es texto plano: sin escape HTML
            'strict_callables' => true,
            'lambdas' => false,
            'inheritance' => false,
            'dynamic_names' => false,
            'strict_tags' => Engine::STRICT_COERCION,
        ]);
    }
}
