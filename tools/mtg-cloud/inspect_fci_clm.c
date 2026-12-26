#include <netcdf.h>
#include <inttypes.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

static int is_interesting_attribute(const char *name) {
    static const char *wanted[] = {
        "_FillValue", "missing_value", "flag_values", "flag_meanings",
        "grid_mapping", "units", "standard_name", "long_name",
        "scale_factor", "add_offset", "crs_wkt", "spatial_ref",
        "GeoTransform", "grid_mapping_name", "longitude_of_projection_origin",
        "perspective_point_height", "semi_major_axis", "semi_minor_axis",
        "sweep_angle_axis", "false_easting", "false_northing", NULL
    };
    for (int i = 0; wanted[i]; i++) if (strcmp(name, wanted[i]) == 0) return 1;
    return 0;
}

static void print_attribute(int gid, int varid, const char *var_path, const char *name) {
    nc_type type;
    size_t length = 0;
    if (nc_inq_att(gid, varid, name, &type, &length) != NC_NOERR) return;
    if (type == NC_CHAR) {
        char *value = (char *)calloc(length + 1, 1);
        if (!value) return;
        if (nc_get_att_text(gid, varid, name, value) == NC_NOERR)
            printf("  ATTR %s.%s = %s\n", var_path, name, value);
        free(value);
        return;
    }
    if (type == NC_STRING) {
        char **values = (char **)calloc(length ? length : 1, sizeof(char *));
        if (!values) return;
        if (nc_get_att_string(gid, varid, name, values) == NC_NOERR) {
            printf("  ATTR %s.%s =", var_path, name);
            for (size_t i = 0; i < length; i++) printf(" %s", values[i] ? values[i] : "");
            printf("\n");
            nc_free_string(length, values);
        }
        free(values);
        return;
    }
    double *values = (double *)calloc(length ? length : 1, sizeof(double));
    if (!values) return;
    if (nc_get_att_double(gid, varid, name, values) == NC_NOERR) {
        printf("  ATTR %s.%s =", var_path, name);
        for (size_t i = 0; i < length && i < 16; i++) printf(" %.12g", values[i]);
        if (length > 16) printf(" ... (%zu values)", length);
        printf("\n");
    }
    free(values);
}

static void inspect_numeric_axis(int gid, int varid, const char *name, int ndims, const int *dimids) {
    if (ndims != 1) return;
    size_t length = 0;
    if (nc_inq_dimlen(gid, dimids[0], &length) != NC_NOERR || length == 0 || length > 1000000) return;
    double *values = (double *)malloc(length * sizeof(double));
    if (!values) return;
    if (nc_get_var_double(gid, varid, values) != NC_NOERR) {
        free(values);
        return;
    }
    double minimum = values[0], maximum = values[0];
    for (size_t i = 1; i < length; i++) {
        if (values[i] < minimum) minimum = values[i];
        if (values[i] > maximum) maximum = values[i];
    }
    const char *direction = length < 2 ? "single" :
        (values[length - 1] > values[0] ? "ascending" :
         (values[length - 1] < values[0] ? "descending" : "constant"));
    printf("  AXIS %s length=%zu first=%.12g last=%.12g min=%.12g max=%.12g direction=%s\n",
           name, length, values[0], values[length - 1], minimum, maximum, direction);
    free(values);
}

static void inspect_categorical_variable(int gid, int varid, const char *path, int ndims, const int *dimids) {
    size_t total = 1;
    for (int i = 0; i < ndims; i++) {
        size_t length = 0;
        if (nc_inq_dimlen(gid, dimids[i], &length) != NC_NOERR ||
            length == 0 || total > 100000000 / length) {
            printf("  DATA %s skipped: invalid or oversized dimensions\n", path);
            return;
        }
        total *= length;
    }
    unsigned char *values = (unsigned char *)malloc(total);
    if (!values) {
        printf("  DATA %s skipped: allocation failed\n", path);
        return;
    }
    int status = nc_get_var_uchar(gid, varid, values);
    if (status != NC_NOERR) {
        printf("  DATA %s read_error=%s\n", path, nc_strerror(status));
        free(values);
        return;
    }
    uint64_t counts[256] = {0};
    for (size_t i = 0; i < total; i++) counts[values[i]]++;
    printf("  DATA %s elements=%zu classes=", path, total);
    int first = 1;
    for (int i = 0; i < 256; i++) {
        if (!counts[i]) continue;
        printf("%s%d:%" PRIu64, first ? "" : ",", i, counts[i]);
        first = 0;
    }
    printf("\n");
    free(values);
}

static void inspect_group(int gid, const char *prefix, int depth) {
    int nvars = 0;
    if (nc_inq_nvars(gid, &nvars) != NC_NOERR) return;
    for (int varid = 0; varid < nvars; varid++) {
        char name[NC_MAX_NAME + 1] = {0};
        nc_type type;
        int ndims = 0, dimids[NC_MAX_VAR_DIMS] = {0}, natts = 0;
        if (nc_inq_var(gid, varid, name, &type, &ndims, dimids, &natts) != NC_NOERR) continue;
        char path[512];
        snprintf(path, sizeof(path), "%s%s%s", prefix, prefix[0] ? "/" : "", name);
        printf("VAR %s type=%d ndims=%d natts=%d", path, (int)type, ndims, natts);
        for (int i = 0; i < ndims; i++) {
            char dimname[NC_MAX_NAME + 1] = {0};
            size_t length = 0;
            nc_inq_dim(gid, dimids[i], dimname, &length);
            printf(" %s=%zu", dimname, length);
        }
        printf("\n");
        for (int att = 0; att < natts; att++) {
            char attname[NC_MAX_NAME + 1] = {0};
            if (nc_inq_attname(gid, varid, att, attname) == NC_NOERR &&
                is_interesting_attribute(attname))
                print_attribute(gid, varid, path, attname);
        }
        if (strcmp(name, "x") == 0 || strcmp(name, "y") == 0)
            inspect_numeric_axis(gid, varid, name, ndims, dimids);
        if (strcmp(name, "cloud_state") == 0 ||
            strcmp(name, "quality_overall_processing") == 0)
            inspect_categorical_variable(gid, varid, path, ndims, dimids);
    }

    int ngroups = 0;
    if (nc_inq_grps(gid, &ngroups, NULL) != NC_NOERR || ngroups <= 0) return;
    int *groups = (int *)malloc((size_t)ngroups * sizeof(int));
    if (!groups) return;
    if (nc_inq_grps(gid, &ngroups, groups) == NC_NOERR) {
        for (int i = 0; i < ngroups; i++) {
            char groupname[NC_MAX_NAME + 1] = {0};
            if (nc_inq_grpname(groups[i], groupname) == NC_NOERR) {
                char child[512];
                snprintf(child, sizeof(child), "%s%s%s", prefix, prefix[0] ? "/" : "", groupname);
                inspect_group(groups[i], child, depth + 1);
            }
        }
    }
    free(groups);
    (void)depth;
}

int main(int argc, char **argv) {
    if (argc != 2) {
        fprintf(stderr, "Usage: inspect_fci_clm <product.nc>\n");
        return 2;
    }
    int ncid = -1;
    int status = nc_open(argv[1], NC_NOWRITE, &ncid);
    if (status != NC_NOERR) {
        fprintf(stderr, "Cannot open NetCDF product: %s\n", nc_strerror(status));
        return 1;
    }
    printf("FCI_CLM_PRODUCT %s\n", argv[1]);
    inspect_group(ncid, "", 0);
    nc_close(ncid);
    return 0;
}
