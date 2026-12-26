# Filter-Hooks für Erweiterungen

Die Erweiterungspunkte, an die Zusatzcode andocken kann. Ohne eigenen Filter verhält sich das Plugin unverändert. Die Hintergründe stehen in [entscheidungen-2.0.md](entscheidungen-2.0.md).

| Filter | Argumente | Wirkung |
|---|---|---|
| `factchecker_section_hints` | `array $hints` (`tree`, `feed`, `url`), `string[] $ressorts` | Hinweise aus den Quellen, die das Modell bei der Ressortwahl sieht. |
| `factchecker_source_counts_in_section` | `int $count`, `array $event` | Zahl der Medien, die für die Mindestzahl eines Ereignisses zählt. Standard ist `publisher_count`. Amtliche Ereignisse und Eilmeldungen sind von der Mindestzahl ausgenommen. |
| `factchecker_section_limit` | `int $limit`, `string $ressort`, `string $ressort` | Höchstzahl der Beiträge je Ressort auf der Startseite. Wird nur aufgerufen, wenn das allgemeine Ressort-Limit größer als 0 ist. Das zweite und dritte Argument sind derzeit gleich. |
| `factchecker_source_limit` | `int $limit`, `int $source_id` | Höchstzahl der Beiträge je Quelle auf der Startseite (0 = keine). |
| `factchecker_source_weight` | `float $weight` (1.0), `int $source_id` | Gewicht einer Quelle über `Factchecker\Display\Limits::source_weight()`. **Das Plugin selbst ruft diese Funktion noch nicht auf**, ein Filter ändert also derzeit nichts an der Anzeige. |
| `factchecker_manage_source` | `bool $allowed` (`manage_options`), `int $source_id` | Ob der aktuelle Benutzer eine Quelle im Detailfenster der Quellenliste verwalten darf. Die übrigen Quellenseiten prüfen weiterhin ihre eigenen Rechte. |

Beispiel:

```php
add_filter(
	'factchecker_source_limit',
	static function ( int $limit, int $source_id ): int {
		return 42 === $source_id ? 1 : $limit;
	},
	10,
	2
);
```
