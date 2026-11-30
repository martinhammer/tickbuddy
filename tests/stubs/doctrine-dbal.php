<?php

declare(strict_types=1);

// Just the Doctrine DBAL constants that OCP\DB\QueryBuilder\IQueryBuilder
// and IExpressionBuilder reference, with DBAL 3's values. Loaded by bootstrap.php for tests only.

namespace Doctrine\DBAL {
	final class ParameterType {
		public const NULL = 0;
		public const INTEGER = 1;
		public const STRING = 2;
		public const LARGE_OBJECT = 3;
	}

	final class ArrayParameterType {
		public const INTEGER = 101;
		public const STRING = 102;
	}
}

namespace Doctrine\DBAL\Query\Expression {
	final class ExpressionBuilder {
		public const EQ = '=';
		public const NEQ = '<>';
		public const LT = '<';
		public const LTE = '<=';
		public const GT = '>';
		public const GTE = '>=';
	}
}

namespace Doctrine\DBAL\Types {
	final class Types {
		public const BOOLEAN = 'boolean';
		public const DATE_MUTABLE = 'date';
		public const DATE_IMMUTABLE = 'date_immutable';
		public const DATETIME_MUTABLE = 'datetime';
		public const DATETIME_IMMUTABLE = 'datetime_immutable';
		public const DATETIMETZ_MUTABLE = 'datetimetz';
		public const DATETIMETZ_IMMUTABLE = 'datetimetz_immutable';
		public const TIME_MUTABLE = 'time';
	}
}
